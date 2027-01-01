# xboard-u

基于 [cedar2025/Xboard](https://github.com/cedar2025/Xboard) 的面板二次开发项目，搭配 [xboard-node-u](https://github.com/Toto0912/xboard-node-u) 使用。本仓库维护面板后端，管理端和用户端前端独立维护。

---

## 最新版本

<!-- 此处只保留最新版本的更新摘要。各版本的详细功能和升级步骤写入《v2.4 起的功能与升级说明》。 -->

[v2.5.5](docs/v2.4%20-%20lastest%20二次开发功能说明.md#v255) 支持**迁移节点前即时上报流量**，并改进节点令牌保护和原生 sing-box 订阅兼容性。

- **节点迁移**　在「节点管理」中迁移或解绑节点时，面板会请求原服务器立即上报流量。单个节点或整批节点最多等待 3 秒。全部确认后自动保存，否则保留原绑定，可重新上报、取消或手动继续。
- **节点令牌保护**　修复内置 Caddy 错误日志可能记录节点令牌的问题。面板和节点端还可协商使用请求头认证，让配置、用户列表和 WebSocket 的请求地址不再携带令牌。
- **订阅兼容**　修复 VLESS、Trojan 的 REALITY 节点缺少可用 uTLS 配置时，原生 sing-box 可能无法加载整份订阅的问题。用户刷新原订阅即可。

迁移前即时上报的确认流程和管理端外观设置需要独立维护的管理端接入对应 API。

**配套节点端**　迁移前即时上报和请求头认证需搭配 [xboard-node-u v2.5.5](https://github.com/Toto0912/xboard-node-u/releases) 或更高版本。

[迁移前即时上报的使用条件](docs/UPGRADE-XBOARD-U.md#迁移前即时上报) · [节点认证与日志设置](docs/UPGRADE-XBOARD-U.md#先保护日志再切换认证) · [v2.4 起的功能与升级说明](docs/v2.4%20-%20lastest%20二次开发功能说明.md)

---

支持以往版本的全部功能，详见 [v1.0 - v2.3 二次开发功能说明](docs/v1.0%20-%20v2.3%20二次开发功能说明.md)。
  - **HY2 端口跳跃与带宽／伪装**：支持连接／服务连续端口范围、固定或随机跳跃间隔及节点端自动转发（详见 [HY2 端口跳跃](docs/HY2-PORT-HOPPING.md)），并支持 [带宽方向换算与 Masquerade 伪装](docs/HYSTERIA2.md)。
  - **CDN 套用（客户端／服务端分离）**：支持推送到客户端的订阅参数与下发到节点的服务端监听参数分别设置与一键同步（详见 [CDN 套用](docs/v1.0%20-%20v2.3%20二次开发功能说明.md#v200)）。
  - **现代客户端订阅转换与默认模板升级**：补齐 Clash Meta / Mihomo 与 Stash 的 [XHTTP 上下行分离](docs/v1.0%20-%20v2.3%20二次开发功能说明.md#v111)，为 Mihomo / Stash Reality 订阅自动启用 `X25519MLKEM768` 密钥交换，完善新版 Surge（VLESS / XHTTP / TUIC / HY2）与旧版 Clash 兼容，并刷新 Sing-box、Clash、Clash Meta / Stash、Surge 默认订阅模板。
  - **自定义出站、路由与 Fallback 回落**：支持 Sing-box / Xray 原生[自定义出站](docs/CUSTOM-OUTBOUNDS.md)与[自定义路由](docs/CUSTOM-ROUTES.md)（兼容旧面板格式），以及 VLESS / Trojan [Fallback 回落](docs/v1.0%20-%20v2.3%20二次开发功能说明.md#v112)。
  - **双栈监听与在线／统计优化**：默认下发双栈监听 `listen_ip: "::"`，优化设备快照同步、队列预算与流量写入，并将节点「在线人数」调整为按最近 10 分钟内单次上报达 64 KiB 门槛去重统计。

---

## 🚀 Quick Start

适合使用 SQLite 快速部署全新面板。请先安装 Git、Docker 和 Docker Compose v2，在终端执行：

```bash
git clone -b main --depth 1 https://github.com/Toto0912/Xboard-u.git && \
cd Xboard-u && \
cp compose.sample.yaml compose.yaml && \
touch .env && \
docker compose run -it --rm \
    -e ENABLE_SQLITE=true \
    -e ENABLE_REDIS=true \
    -e ADMIN_ACCOUNT=admin@example.com \
    xboard php artisan xboard:install && \
docker compose up -d
```

> 安装后访问：`http://服务器IP:7001`。请保存安装时显示的管理员邮箱、密码和管理后台地址。
>
> `admin@example.com` 可替换成自己的管理员邮箱。已有面板请使用迁移指南，不要重新初始化。

---

### 更新

从 v2.5.2、v2.5.3 或 v2.5.4 [升级到 v2.5.5](docs/v2.4%20-%20lastest%20二次开发功能说明.md#升级到-v255) 无新增数据库迁移。更早版本请先核对[插件迁移要求](docs/v2.4%20-%20lastest%20二次开发功能说明.md#升级到-v252)。

**先更新面板，再按需更新节点端。** 旧节点可继续使用。仅修复内置 Caddy 错误日志和原生 sing-box 订阅时，无需升级节点端。

备份数据库、`.env`、主题和插件目录，保留原有挂载及 `storage/theme/` 下的隐藏目录。使用独立 Caddy 或外层反向代理时，请先检查[代理配置与日志](docs/UPGRADE-XBOARD-U.md#先保护日志再切换认证)。

- 若面板镜像使用 `latest` 标签，更新时会拉取最新正式版。
- 若固定了版本号，请先将面板镜像标签改为 `v2.5.5`。

在原安装目录执行以下命令。

```bash
docker compose pull && docker compose up -d
```

检查容器日志，确认所有面板实例、WebSocket 服务和管理端资源均已更新，再刷新管理页面。若要启用请求头认证，请先确认代理能透传 `Authorization`。

旧面板镜像由 Docker 管理，Linux 默认存放在 `/var/lib/docker`（经典存储驱动）或 `/var/lib/containerd`（containerd 镜像存储）。如需清理，可在更新前用 `docker compose images -q xboard` 记下镜像 ID，确认新版运行正常后用 `docker image rm <旧镜像ID>` 删除旧镜像。

---

## 📖 安装与迁移

- [使用 aaPanel + Docker 部署（推荐，MySQL）](docs/AAPANEL-MYSQL-UPGRADE.md)
- [从原版 Xboard 迁移到 xboard-u](docs/UPGRADE-XBOARD-U.md)

---

## 插件开发

开发者无需修改 Xboard-u 核心源码，就可以通过插件监听面板事件、自动处理工单、在管理端添加菜单和业务页面，或将已有数据绘制成统计图表。

### 实际应用参考

以下是开发者可以根据业务需求自行实现的插件功能。

| 自定义功能 | 实现效果 |
| --- | --- |
| Telegram 工单通知 | 用户提交工单后，自动通知指定管理员或客服群组 |
| 工单自动分类 | 根据工单内容，将问题归入「支付异常」「节点故障」等分类 |
| AI 自动回复 | 接入 AI 大模型，自动解答用户常见问题 |
| 工单自动分配 | 根据业务类型，将工单分配给不同客服 |
| 服务器续费管理 | 在后台新增管理页面，记录服务器租金、供应商及到期时间 |
| 套餐销量排行 | 用柱状图对比各套餐的已支付订单数 |
| 用户增长趋势 | 用折线图展示每日新增用户数量 |
| 节点流量统计 | 对比各节点的流量消耗，查看用量随时间的变化 |

### 开发指南与示例

插件开发者可沿用原版 Xboard 的 `admin_menus` 和 `admin_crud` 声明添加菜单、生成列表和表单。Xboard-u 还支持在只读页面通过 `chart` 声明绘制折线图、柱状图和面积图，无需重新编译管理端。

- [插件开发指南](docs/PLUGIN-DEVELOPMENT.md)
- [插件开发示例及 ZIP 下载](docs/plugin-examples/README.md) · [工单事件标记](docs/plugin-examples/README.md#工单事件标记) · [公告分类](docs/plugin-examples/README.md#公告分类) · [流量趋势](docs/plugin-examples/README.md#流量趋势)
- [插件功能验收记录](docs/plugin-examples/VERIFICATION.md)

> 请只安装可信的 PHP 插件。禁用插件会隐藏菜单并保留数据，卸载可能删除插件业务数据。

---

## 管理端外观

打开「系统管理 → 主题配置 → 管理端主题」。仅需更换主题色和背景时，在内置 Xboard 卡片下点击「主题设置」即可。也可以上传 JSON 配色或 ZIP 主题包。管理端和用户端分别设置。

[下载极光 1.4.0 ZIP](docs/admin-appearances/packages/aurora-1.4.0.zip) · [核对文件校验值](docs/admin-appearances/packages/SHA256SUMS)

极光提供 14 项设置。除主题色和背景外，还可调整不透明度、磨砂、侧栏宽度和外边距、菜单形状和间距、卡片圆角，以及两种动画和三个雨滴参数。

首次上传后点击「启用主题」。已安装极光时，在同一页签上传更高版本的 ZIP，核对作者、版本和需要重置的设置后再确认。

**站点与个人设置**　在「极光 → 主题设置」中调整外观和动画会影响全站管理端。只想在自己的浏览器里暂停动画时，打开顶栏「主题外观」，取消勾选「启用主题动画」。

主题作者可以用 `configs` 声明最多 32 项设置，选用 9 种[内置交互动画](docs/admin-appearances/README.md#内置交互动画)，也可用 [`motion.css`](docs/admin-appearances/README.md#可选的动画样式表-motioncss) 编写动画样式，或用 [`theme.js`](docs/admin-appearances/README.md#极光如何控制两种动画) 实现交互。通过[脚本参数绑定](docs/admin-appearances/README.md#脚本参数绑定)，管理员可以用开关和下拉框调整脚本效果。

> **只启用可信主题。** JavaScript 可以读取后台页面和登录信息，并以管理员身份执行操作。自定义 CSS 可能遮挡控件。个人动画开关不会阻止脚本运行。
>
> 启用前请点击「复制强制默认外观地址」并私下保存。若后台无法操作，在新标签页打开该地址。没有保存链接时，可将示例 `https://example.com/实际后台路径?appearance=default#/config/theme` 换成自己的域名和管理入口。登录后启用 Xboard，必要时恢复原配色并清空背景，再退出强制默认外观。提醒其他管理员关闭或重载旧页面。

[主题安装、制作与恢复指南](docs/admin-appearances/README.md) · [自定义主题设置项](docs/admin-appearances/README.md#自定义主题设置项) · [升级与回退](docs/UPGRADE-XBOARD-U.md#管理端外观升级检查)

---

## 节点手动证书

进入节点的「高级设置 → 证书配置」，按证书所在位置选择模式。

| 模式 | 填写内容 | 下发给节点的字段 |
| --- | --- | --- |
| 粘贴 PEM 证书 | 完整证书链和私钥，保留 PEM 首尾标记和换行 | `content` · `cert_content`、`key_content` |
| 节点文件路径 | 节点进程可读取的证书和私钥文件路径。使用 Docker 时填写节点容器内的路径 | `file` · `cert_file`、`key_file` |

旧版 `Manual / File` 中成对填写的 PEM 或文件路径会在下次下发时自动识别，无需重新保存。切换模式并保存后，面板会清除另一种手动模式的证书和私钥字段。

---

## 自定义出站与路由

以下内容在面板的节点高级设置中填写，不在本地服务器配置文件中填写。

- [自定义出站](docs/CUSTOM-OUTBOUNDS.md)
- [自定义路由](docs/CUSTOM-ROUTES.md)

HY2 配置：[带宽与伪装](docs/HYSTERIA2.md) · [端口跳跃](docs/HY2-PORT-HOPPING.md)。

---

## 许可

沿用 [MIT License](LICENSE)，保留上游版权信息。版本变化见 [CHANGELOG](CHANGELOG.md)。
