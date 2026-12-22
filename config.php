<?php
// PHP 5.3 ~ PHP 8.x
// 部署后请修改 app_key_b64 和 admin_token
return array(
    'db_path'        => __DIR__ . '/data/stats.sqlite',
    'app_key_b64'    => 'REPLACE_WITH_32_BYTE_BASE64_KEY', // 32 bytes
    'admin_token'    => 'REPLACE_WITH_ADMIN_TOKEN',
    'latest_version' => '2.3.5.8-alpha6',
    'github_repo' => 'AndroidIDE-CN/AIDE-Plus',
    'latest_version_source' => 'https://api.github.com/repos/AndroidIDE-CN/AIDE-Plus/releases/latest',
    'latest_version_ttl' => 300,
    'online_window'  => 300, // 秒，5分钟内活跃算同时启动
    'dashboard_days' => 30,
    'timezone'       => 'Asia/Shanghai'
);
