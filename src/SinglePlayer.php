<?php

declare(strict_types=1);

namespace Integration\UCenter;

use App\Models\Player;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class SinglePlayer
{
    public function handle(Request $request, Closure $next)
    {
        if ($request->routeIs('admin.players.owner')) {
            $destination = filter_var($request->input('uid'), FILTER_VALIDATE_INT);
            $player = $request->route('player');
            if (!$destination || !$player instanceof Player) {
                return $next($request);
            }

            return $this->write($request, $next, $destination, $player);
        }

        return $this->write($request, $next, $request->user()->uid);
    }

    private function write(Request $request, Closure $next, int $destination, ?Player $player = null)
    {
        return DB::transaction(function () use ($request, $next, $destination, $player) {
            $owner = User::query()->lockForUpdate()->find($destination);
            if ($owner === null) {
                return $next($request);
            }
            if ($player !== null) {
                $player = Player::query()->lockForUpdate()->findOrFail($player->getKey());
                $request->route()->setParameter('player', $player);
                if ($player->uid === $destination) {
                    return $next($request);
                }
            }
            if ($owner->players()->exists()) {
                return json('一个皮肤站账号只能拥有一个角色。', 1);
            }

            return $next($request);
        });
    }
}
