<?php

declare(strict_types=1);

namespace Integration\UCenter;

use App\Events\PlayerWasAdded;
use App\Events\UserRegistered;
use App\Models\Player;
use App\Models\User;
use App\Rules\PlayerName;
use Blessing\Filter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class Accounts
{
    public function __construct(private Settings $settings, private Filter $filter)
    {
    }

    public function linkedUser(int $remoteId): ?User
    {
        $id = $this->bindings()->where('ucenter_uid', $remoteId)->value('user_id');

        return $id === null ? null : User::find($id);
    }

    public function remoteId(User $user): ?int
    {
        $id = $this->bindings()->where('user_id', $user->uid)->value('ucenter_uid');

        return $id === null ? null : (int) $id;
    }

    public function bind(User $user, int $remoteId): void
    {
        Cache::lock('ucenter:account-binding', 30)->block(5, function () use ($user, $remoteId): void {
            $boundUser = $this->linkedUser($remoteId);
            $boundId = $this->remoteId($user);
            if ($boundUser?->uid === $user->uid && $boundId === $remoteId) {
                return;
            }
            if ($boundUser !== null || $boundId !== null) {
                throw ValidationException::withMessages(['account' => '该账号已经绑定。']);
            }

            $this->insertBinding($remoteId, $user);
        });
    }

    public function provision(int $remoteId, string $email, string $username, string $ip, ?string $playerName = null): User
    {
        return Cache::lock('ucenter:account-binding', 30)->block(5, function () use (
            $remoteId,
            $email,
            $username,
            $ip,
            $playerName,
        ): User {
            $linked = $this->linkedUser($remoteId);
            if ($linked !== null) {
                return $linked;
            }

            Validator::make(['email' => $email], ['email' => 'required|email|max:100'])->validate();
            $this->checkRegistrationAvailability($email, $ip, $playerName);

            return DB::transaction(function () use ($remoteId, $email, $username, $ip, $playerName): User {
                $user = new User();
                $user->email = $email;
                $user->nickname = mb_substr($playerName ?? $username, 0, 50);
                $user->score = (int) option('user_initial_score');
                $user->avatar = 0;
                $user->permission = User::NORMAL;
                $user->ip = $ip;
                $user->register_at = now();
                $user->last_sign_at = now()->subDay();
                $hash = app('cipher')->hash(bin2hex(random_bytes(16)), config('secure.salt'));
                $user->password = $this->filter->apply('user_password', $hash);
                $user->save();

                $this->insertBinding($remoteId, $user);
                event('auth.registration.completed', [$user]);
                event(new UserRegistered($user));
                if ($playerName !== null) {
                    $this->createFirstPlayer($user, $playerName);
                }

                return $user;
            });
        });
    }

    public function resolveSyncUser(int $remoteId, string $email, string $username, string $ip): ?User
    {
        $result = Cache::lock('ucenter:account-binding', 30)->block(5, function () use ($remoteId, $email, $username) {
            $linked = $this->linkedUser($remoteId);
            if ($linked !== null) {
                return $linked;
            }

            return DB::transaction(function () use ($remoteId, $email, $username) {
                $matches = User::whereRaw('LOWER(email) = ?', [strtolower($email)])->limit(2)->lockForUpdate()->get();
                if ($matches->isEmpty()) {
                    return false;
                }

                $user = $matches->first();
                if ($matches->count() !== 1 || $user->permission === User::BANNED
                    || $user->nickname !== $username || $this->remoteId($user) !== null
                    || !filter_var(env('UCENTER_TRUST_VERIFIED_EMAIL', false), FILTER_VALIDATE_BOOLEAN)
                    || !$user->players()->where('name', $username)->pluck('name')->containsStrict($username)) {
                    return null;
                }

                $user->email = $email;
                $user->nickname = $username;
                $user->save();
                $this->insertBinding($remoteId, $user);

                return $user;
            });
        });

        return $result === false ? $this->provision($remoteId, $email, $username, $ip) : $result;
    }

    public function checkRegistrationAvailability(string $email, string $ip, ?string $playerName): void
    {
        if ($this->sameEmail($email) !== null) {
            throw ValidationException::withMessages(['account' => '此邮箱已在皮肤站注册。请用 UCenter 账号登录，然后确认已有账号。']);
        }
        if (User::where('ip', $ip)->count() >= (int) option('regs_per_ip')) {
            throw ValidationException::withMessages(['account' => trans('auth.register.max', ['regs' => option('regs_per_ip')])]);
        }
        if ($playerName !== null && Player::where('name', $playerName)->exists()) {
            throw ValidationException::withMessages(['player_name' => trans('user.player.add.repeated')]);
        }
    }

    public function sameEmail(string $email): ?User
    {
        return User::whereRaw('LOWER(email) = ?', [strtolower($email)])->oldest('uid')->first();
    }

    public function ensureLoginPlayer(User $user, string $name): void
    {
        if (Validator::make(['name' => $name], ['name' => [
            'required',
            new PlayerName(),
            'min:'.option('player_name_length_min'),
            'max:'.option('player_name_length_max'),
        ]])->fails()) {
            return;
        }

        DB::transaction(function () use ($user, $name): void {
            $owner = SinglePlayer::lockOwner($user->uid);
            if ($owner === null || $owner->players()->exists() || Player::where('name', $name)->exists()) {
                return;
            }

            $this->createFirstPlayer($owner, $name);
        });
    }

    private function insertBinding(int $remoteId, User $user): void
    {
        DB::table('ucenter_bindings')->insert([
            'instance' => $this->settings->instance(),
            'ucenter_uid' => $remoteId,
            'user_id' => $user->uid,
        ]);
    }

    private function bindings()
    {
        return DB::table('ucenter_bindings')->where('instance', $this->settings->instance());
    }

    private function createFirstPlayer(User $user, string $name): void
    {
        if ($user->players()->exists()) {
            throw ValidationException::withMessages(['player_name' => '一个皮肤站账号只能拥有一个角色。']);
        }

        event('player.adding', [$name, $user]);
        $player = $user->players()->create(['name' => $name, 'tid_skin' => 0, 'tid_cape' => 0]);
        event('player.added', [$player, $user]);
        event(new PlayerWasAdded($player));
    }
}
