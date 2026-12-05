# Blessing Skin UCenter 对接

通过 UCenter REST API 登录和注册 Blessing Skin。插件支持外部注册引导、已有账号绑定、单角色限制和与已配置论坛的同步登录。所有接入点由插件提供。

## 安装

1. 以 Blessing Skin 6.0.2 和 PHP 8.3 为部署基线。PHP 需要启用 `curl` 和 `openssl`，并能校验 UCenter 的 HTTPS 证书。
2. 在插件管理中停用「论坛数据对接」「单角色限制」和「关闭注册功能」。UCenter 对接会自行执行单角色限制，并提供关闭站内注册的设置。
3. 在「插件管理」上传发布提供的 ZIP。安装包应包含 `ucenter-integration/package.json`。手动安装时，将整个 `ucenter-integration` 目录放到皮肤站的 `plugins/`，确认该目录直接包含 `package.json`。
4. 启用「UCenter 对接」，由超级管理员打开「插件配置 → UCenter 对接」配置接口。启用时会创建插件自己的 UID 绑定表。

升级时，用新版 ZIP 上传覆盖同一个 `ucenter-integration` 目录，再刷新插件管理查看版本。现有启用状态、插件配置和账号绑定会保留。

## UCenter REST 配置

在 UCenter 的 RESTful API 管理中创建一组应用凭据，并启用所需接口：

| 接口权限 | 用途 |
| --- | --- |
| `/user/login` | 登录和绑定时验证 UCenter 账号 |
| `/user/register` | 允许皮肤站发起注册时创建 UCenter 账号 |
| `/user/synlogin` | 发起皮肤站到论坛的同步登录 |

将 UCenter HTTPS 地址、REST AppID 和 REST Secret 填入插件配置。UCenter REST 服务依赖其自身的 Redis 配置。保存后，在原登录表单输入 UCenter 用户名或注册邮箱及当前密码。绑定后的账号每次都由 UCenter 验证密码，UCenter 改密后直接使用新密码登录。未绑定的皮肤站账号继续使用本地密码。

### 注册与绑定

- 开放站内注册时，访客可从皮肤站注册页进入 UCenter 注册。注册成功会创建 UCenter 账号和皮肤站账号，并绑定两侧 UID。
- 使用外部注册时，勾选「关闭站内注册」并填写外部 HTTPS 注册网址。皮肤站的两个注册入口会提供该链接，外部注册完成后可返回皮肤站用 UCenter 登录。
- 已有同邮箱皮肤站账号时，UCenter 验证成功后会提示输入原皮肤站密码。验证通过后使用原皮肤站账号并建立 UID 绑定。
- 使用 UCenter 凭据登录时，若账号还没有角色，插件会按 UCenter 用户名创建默认角色。角色名须符合本站规则且未被占用。已有角色继续沿用原名称和皮肤，无法创建默认角色时仍可登录。
- UCenter 对接启用后，每个皮肤站账号最多可新增或接收一个 Minecraft 角色。原有多角色账号可继续使用已有角色，减少到零个之前不能再增加。

## 传统应用通信与同步登录

1. 在 UCenter「应用管理」新增一个传统应用。应用 URL 填皮肤站对外 HTTPS 地址，接口文件名填 `ucenter-sync`，开启「同步登录」。UCenter 会访问皮肤站的 `/api/ucenter-sync`。
2. 将该传统应用的 ID 和通信密钥填入插件的「传统应用 ID」和「通信密钥」。这两个字段对应 UCenter「应用管理」记录。
3. 在「同步目标」中每行填写一个已启用同步登录的 HTTPS 站点源地址，例如 `https://forum.example.com`。应用使用非默认端口时一并填写端口。
4. 刷新 UCenter「应用管理」，确认皮肤站条目显示「通信成功」。随后用已绑定账号分别测试从皮肤站登录论坛、从论坛登录皮肤站。打开目标站的用户中心确认会话。

同步回调需要在用户浏览器里为目标站点设置会话 Cookie。站点域名、浏览器的跨站 Cookie 策略和论坛会员记录都会影响同步。建议在实际部署域名与目标浏览器上逐方向验证。

## 常见问题

| 现象 | 检查 |
| --- | --- |
| UCenter REST 登录失败 | 核对 HTTPS 地址、REST AppID、REST Secret、接口授权和 UCenter Redis 状态。PHP 需要信任 UCenter HTTPS 证书链。 |
| UCenter 后台显示「通信失败」 | 核对传统应用的通信密钥和接口文件名。确认 UCenter 主机可通过 HTTPS 访问皮肤站回调，且反向代理保留查询参数并直接返回响应。 |
| 后台显示「通信成功」，论坛仍未登录 | 检查两应用的「同步登录」开关、插件的同步目标列表、用户的论坛会员记录及浏览器的 Cookie 策略。 |
| 登录要求确认现有账号 | 该邮箱已在皮肤站注册。输入原皮肤站密码，以保留原账号及角色。 |
