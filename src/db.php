<?php

/**
 * 建立並回傳連向稽核日誌資料庫的 PDO 實例。
 *
 * @return PDO
 */
function createActDbConnection()
{
    // 從環境變數讀取連線設定，未設定時使用本機 Docker 預設值
    $host = getActEnv('DB_HOST', 'db');
    $port = getActEnv('DB_PORT', '3306');
    $dbName = getActEnv('DB_NAME', 'act_mvp');
    $username = getActEnv('DB_USER', 'root');
    $password = getActEnv('DB_PASS', 'root_secret');

    $dsn = sprintf(
        'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
        $host,
        $port,
        $dbName
    );

    $options = array(
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION, // 發生 SQL 錯誤時拋出 PDOException
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,       // 預設以關聯陣列回傳查詢結果
        PDO::ATTR_EMULATE_PREPARES   => false,               // 關閉模擬預處理，交由 MySQL 原生處理型別與參數綁定
    );

    return new PDO($dsn, $username, $password, $options);
}

/**
 * 取得環境變數值；若未設定或為空字串，則回傳預設值。
 *
 * @param string $key
 * @param string $default
 * @return string
 */
function getActEnv($key, $default = '')
{
    // 優先從 getenv() 讀取，其次檢查 $_ENV，確保在 CLI 與 Web 環境都能取得值
    $value = getenv($key);

    if ($value === false && isset($_ENV[$key])) {
        $value = $_ENV[$key];
    }

    if ($value === false || $value === null || $value === '') {
        return $default;
    }

    return (string) $value;
}