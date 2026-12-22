# AIDE+ 设备统计后端（PHP + SQLite）

AIDE+ Android 客户端使用的加密统计后端，支持设备量、日活、同时启动、启动总量、版本变化、自定义事件和走势图。

## 文件

```text
api.php         AES-256-CBC + HMAC 加密统计接口
index.php       公开统计页面（四卡片 + 走势图 + 明细）
dashboard.php   带 admin_token 的管理页面
stats_json.php  管理 JSON 接口（需要 token）
device.php      api.php 兼容入口
lib.php         统计逻辑、加密校验、SQLite
config.php      配置
data/           SQLite 数据库目录（运行时自动创建）
java/cn/myfz/tols/
                Android 侧 DeviceIdManagert.java / DeviceStatsClient.java
```

## 配置

上传前已将真实密钥替换为占位符，部署时必须修改：

```php
'app_key_b64'    => 'REPLACE_WITH_32_BYTE_BASE64_KEY',
'admin_token'    => 'REPLACE_WITH_ADMIN_TOKEN',
```

生成密钥：

```bash
openssl rand -base64 32
```

然后把同一个值填到：

```text
config.php 的 app_key_b64
java/cn/myfz/tols/DeviceStatsClient.java 的 APP_KEY_B64
```

不要把真实密钥提交到公开仓库。

## 部署

```text
PHP 7.4+ / 8.x
扩展：pdo_sqlite、openssl、curl
```

上传后创建并授权：

```bash
mkdir -p data
chown -R www:www data
chmod -R 775 data
```

Apache 已带 `data/.htaccess`；Nginx 请额外加：

```nginx
location ^~ /totals/data/ {
    deny all;
}
```

入口：

```text
https://你的域名/totals/index.php
https://你的域名/totals/api.php
```

建议把 Web 根目录直接指向 `totals` 或配置反代，使 App 使用：

```text
https://你的域名/totals
```

## 接口

App 通过 HTTPS 提交：

```text
v=1&iv=<base64>&data=<base64>&mac=<hex>
```

协议：

```text
AES-256-CBC
HMAC-SHA256("1|iv|data")
```

响应同样是加密 JSON。只有 `stats` 事件返回指标和走势图。

支持事件：

```text
start / heartbeat / stats / stop / custom
```

支持 `events` 数组批量上报。

## 数据库

首次访问自动创建：

```text
devices
daily_active
launches
online
version_changes
events
meta
```

最新版本会从 `https://aide.eu.org/` 页面里的 GitHub release 链接解析并缓存 300 秒。

## Android 集成

把 `java/cn/myfz/tols/` 两个 Java 文件放入项目同包路径：

```text
cn/myfz/tols/DeviceIdManagert.java
cn/myfz/tols/DeviceStatsClient.java
```

初始化：

```java
DeviceIdManagert manager = new DeviceIdManagert(this);
manager.init();
```

`init()` 会自动完成设备 ID 校验、start、heartbeat、stats。

## 注意

- `data/stats.sqlite` 不提交到仓库，由运行环境自动生成；
- `admin_token` 只用于 `dashboard.php` / `stats_json.php`；
- `index.php` 是公开查看页；
- 不要把真实 `app_key_b64` 和 `admin_token` 提交到公开仓库。
