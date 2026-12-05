# Blessing Skin UCenter 对接

通过 UCenter REST API 登录和注册 Blessing Skin。插件支持外部注册引导、已有账号绑定、单角色限制，以及与语音站、用户中心的同步登录和登出。所有接入点由插件提供。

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
| `/user/synlogin` | 发起皮肤站到其他应用的同步登录 |
| `/user/synlogout` | 发起皮肤站到其他应用的同步登出 |

将 UCenter HTTPS 地址、REST AppID 和 REST Secret 填入插件配置。UCenter REST 服务依赖其自身的 Redis 配置。插件启用后，原登录表单始终先向 UCenter 验证用户名或注册邮箱及密码。UCenter 确认账号不存在时，未绑定的独立皮肤站账号仍可使用本地密码。UCenter 密码错误、限流、配置缺失或服务不可用时，直接返回登录失败。已有同邮箱皮肤站账号在首次使用 UCenter 登录时需按提示确认绑定。

### 注册与绑定

- 开放站内注册时，访客可从皮肤站注册页进入 UCenter 注册。注册成功会创建 UCenter 账号和皮肤站账号，并绑定两侧 UID。
- 使用外部注册时，勾选「关闭站内注册」并填写外部 HTTPS 注册网址。皮肤站的两个注册入口会提供该链接，外部注册完成后可返回皮肤站用 UCenter 登录。
- 已有同邮箱皮肤站账号时，UCenter 验证成功后会提示输入原皮肤站密码。验证通过后使用原皮肤站账号并建立 UID 绑定。
- 使用 UCenter 凭据登录时，若账号还没有角色，插件会按 UCenter 用户名创建默认角色。角色名须符合本站规则且未被占用。已有角色继续沿用原名称和皮肤，无法创建默认角色时仍可登录。
- UCenter 对接启用后，每个皮肤站账号最多可新增或接收一个 Minecraft 角色。原有多角色账号可继续使用已有角色，减少到零个之前不能再增加。

## 传统应用通信与同步登录

新增业务站参考 [UCenter 同步登录与登出接入参考](docs/sync-integration.md)。

1. 在 UCenter「应用管理」新增一个传统应用。应用 URL 填皮肤站对外 HTTPS 地址，接口文件名填 `bs-sync`，开启「同步登录」。UCenter 会访问皮肤站的 `/api/bs-sync`。
2. 将该传统应用的 ID 填入插件的「传统应用 ID」。在 UCenter「应用管理」中，把皮肤站传统应用的通信密钥设为与插件 REST Secret 相同的值。插件用同一个 Secret 校验回调。
3. 在「同步登录回调地址」中每行填写一个参与同步的完整 HTTPS 回调 URL，例如 `https://www.acgnai.top/api/acgnai-sync` 和 `https://u.ai-hobbyist.com/api/aih-uc-sync`。从旧版升级时，记下原有来源并按 UCenter 里登记的接口名补齐路径，再保存新列表。一站一个来源，空列表关闭跨站同步。目标需要信任皮肤站来源并按 `return_path` 回跳。
4. 刷新 UCenter「应用管理」，确认三站均显示「通信成功」。再用已绑定账号从各站分别登录，打开另外两站的受保护页面确认会话。

同步回调通过浏览器顶层导航为目标站点设置会话 Cookie。请使用实际部署域名与目标浏览器逐方向验证。

从业务站同步回皮肤站时，源站须发起到 `/api/bs-sync` 的顶层跳转，保留站点来源，并携带本站相对 `return_path`。将该站点的完整回调 URL 加入皮肤站的列表。皮肤站验证签名及已绑定账号后，跳过发起站，按列表顺序同步其他目标，最后返回发起站指定的页面。

Discuz 接入时，先部署能处理顶层同步并返回 `303` 的论坛回调。在 UCenter 将论坛的接口文件名设为 `discuz-sync.php`，再将论坛的 HTTPS 源加入插件名单。

## 同步登出

使用原有「退出登录」入口。已绑定 UCenter 的皮肤站账号退出后，浏览器从首页依次访问允许名单中的回调并回到皮肤站。语音站或用户中心发起时，浏览器经皮肤站继续访问另一个业务站，然后回到发起站。同步登出需要皮肤站 REST 应用授权 `/user/synlogout`，并沿用同步登录的可信源及 `return_path` 设置。

协调部署皮肤站插件和两个业务站程序，并在 UCenter 更新三站的接口文件名。用同一个 UCenter 账号登录三站，分别从每站退出一次。每次都刷新另外两站的登录后页面确认会话已结束，再登录三站开始下一轮。

## 常见问题

| 现象 | 检查 |
| --- | --- |
| UCenter REST 登录失败 | 核对 HTTPS 地址、REST AppID、REST Secret、接口授权和 UCenter Redis 状态。PHP 需要信任 UCenter HTTPS 证书链。 |
| UCenter 后台显示「通信失败」 | 核对传统应用通信密钥是否与插件 REST Secret 一致，并检查接口文件名。确认 UCenter 主机可通过 HTTPS 访问皮肤站回调，且反向代理保留查询参数并直接返回响应。 |
| 后台显示「通信成功」，业务站仍未同步 | 检查应用的「同步登录」开关、接口文件名、可信来源名单和浏览器回跳。 |
| 登录要求确认现有账号 | 该邮箱已在皮肤站注册。输入原皮肤站密码，以保留原账号及角色。 |
