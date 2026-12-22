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

最新版本直接从 GitHub API `https://api.github.com/repos/AndroidIDE-CN/AIDE-Plus/releases/latest` 获取（备用 GitHub Releases Atom），缓存 300 秒；不请求 `aide.eu.org`。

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

## English

### Overview
Encrypted device statistics backend for AIDE+, using PHP and SQLite. It supports device count, daily active users, concurrent launches, total launches, version changes, custom events, and trend data.

### Configuration
Before deployment, replace the placeholders in `config.php`:
```php
'app_key_b64' => 'REPLACE_WITH_32_BYTE_BASE64_KEY',
'admin_token' => 'REPLACE_WITH_ADMIN_TOKEN',
```
Generate a key:
```bash
openssl rand -base64 32
```
Use the same `APP_KEY_B64` in `java/cn/myfz/tols/DeviceStatsClient.java`.

### Deployment
1. Upload the PHP files and create a writable `data/` directory.
2. Ensure PHP has `pdo_sqlite` and `openssl`.
3. Open `/index.php` for the public statistics page, or `/dashboard.php?token=...` for the admin page.
4. The Android client must use HTTPS endpoint `/totals` and the same encryption key.

### API
The client sends AES-256-CBC encrypted form data:
```text
v=1&iv=...&data=...&mac=...
```
Supported events: `start`, `heartbeat`, `stats`, `stop`, `custom`. Batch uploads use an `events` array.

## 日本語

### 概要
PHP と SQLite を使用した AIDE+ 向けの暗号化統計バックエンドです。デバイス数、日次アクティブ、同時起動、累計起動、バージョン変更、カスタムイベント、推移データに対応します。

### 設定
デプロイ前に `config.php` のプレースホルダーを置き換えてください：
```php
'app_key_b64' => 'REPLACE_WITH_32_BYTE_BASE64_KEY',
'admin_token' => 'REPLACE_WITH_ADMIN_TOKEN',
```
キーの生成：
```bash
openssl rand -base64 32
```
同じキーを `java/cn/myfz/tols/DeviceStatsClient.java` の `APP_KEY_B64` に設定します。

### デプロイ
1. PHP ファイルをアップロードし、書き込み可能な `data/` を作成します。
2. PHP の `pdo_sqlite` と `openssl` を有効にします。
3. 公開統計ページは `/index.php`、管理ページは `/dashboard.php?token=...` です。
4. Android クライアントは HTTPS の `/totals` と同一の暗号キーを使用します。

### API
クライアントは AES-256-CBC で暗号化したフォームデータを送信します：
```text
v=1&iv=...&data=...&mac=...
```
イベントは `start`、`heartbeat`、`stats`、`stop`、`custom` に対応し、`events` 配列による一括送信も可能です。

