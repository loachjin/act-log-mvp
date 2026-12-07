<?php

header('Content-Type: application/json; charset=utf-8');

// 載入資料庫連線函式與核心解析／寫入元件
require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../ActLogParser.php';
require_once __DIR__ . '/../ActLogger.php';

// 呼叫 db.php 中的函式建立並取得連向資料庫的 PDO 實例
$pdo = createActDbConnection();

// 初始化 SQL 解析器與稽核日誌寫入器
$parser = new ActLogParser();
$logger = new ActLogger($pdo);

// 建立共用的操作上下文資訊（class 採 mem / ag / admin 短碼規範）
$baseContext = array(
    'ctrl_id'   => 1, // 動作／功能編號（必填整數，各測試案例可個別覆蓋）
    'user_id'   => 10,   // 操作者 ID（選填整數，未提供時 ActLogger 預設為 0）
    'account'   => 'demo_admin', // 操作者帳號
    'class'     => ActLogger::CLASS_ADMIN, // 身分短碼：mem（會員）、ag（代理）、admin（管理者）
    'client_ip' => isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '127.0.0.1', // 來源 IP
    'host'      => isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : 'localhost:8080',  // 請求主機
    'path'      => isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '/test-logger.php', // 請求路徑
);

// 定義 INSERT / UPDATE / DELETE 三種 CRUD 測試案例，涵蓋 admin、ag、mem 三種角色短碼
// 預期 sub_ctrl_id 會由 ActLogger 依 action 自動對應為：insert -> 1、update -> 2、delete -> 3
$testCases = array(
    array(
        'name'    => 'insert_test_admin',
        'sql'     => "INSERT INTO users (name, email) VALUES ('Charlie', 'charlie@example.com')",
        'context' => array_merge($baseContext, array(
            'ctrl_id' => 1,
            'class'   => ActLogger::CLASS_ADMIN,
        )),
    ),
    array(
        'name'    => 'update_test_agent',
        'sql'     => "UPDATE users SET name = 'Alice' WHERE id = 10",
        'context' => array_merge($baseContext, array(
            'ctrl_id' => 2,
            'class'   => ActLogger::CLASS_AGENT,
        )),
    ),
    array(
        'name'    => 'delete_test_member',
        'sql'     => "DELETE FROM users WHERE id = 10",
        'context' => array_merge($baseContext, array(
            'ctrl_id' => 3,
            'class'   => ActLogger::CLASS_MEMBER,
        )),
    ),
);

// 收集每一組測試案例的執行結果
$results = array();

try {
    // 依序執行正常 CRUD 測試案例，驗證解析結構與寫入後的 lastInsertId
    foreach ($testCases as $case) {
        $parsed = $parser->parse($case['sql']);
        $insertedId = $logger->log($parsed, $case['context']);

        $results[] = array(
            'case'        => $case['name'],
            'status'      => 'ok',
            'inserted_id' => $insertedId,
            'parsed'      => $parsed,
        );
    }

    // 邊界防呆測試 1：刻意移除 ctrl_id，驗證 ActLogger 是否拋出 InvalidArgumentException
    $missingCtrlResult = array(
        'case'   => 'missing_ctrl_id_check',
        'status' => 'unexpected_success',
    );

    try {
        $parsedForMissingCtrl = $parser->parse("UPDATE users SET name = 'NoCtrl' WHERE id = 1");
        $invalidCtrlContext = $baseContext;
        unset($invalidCtrlContext['ctrl_id']);
        $logger->log($parsedForMissingCtrl, $invalidCtrlContext);
    } catch (InvalidArgumentException $e) {
        $missingCtrlResult = array(
            'case'            => 'missing_ctrl_id_check',
            'status'          => 'expected_exception',
            'exception_class' => get_class($e),
            'message'         => $e->getMessage(),
        );
    }

    $results[] = $missingCtrlResult;

    // 邊界防呆測試 2：傳入不支援的 class 值，驗證身分短碼白名單防呆
    $invalidClassResult = array(
        'case'   => 'invalid_class_check',
        'status' => 'unexpected_success',
    );

    try {
        $parsedForInvalidClass = $parser->parse("UPDATE users SET name = 'BadClass' WHERE id = 1");
        $invalidClassContext = array_merge($baseContext, array(
            'class' => 'guest',
        ));
        $logger->log($parsedForInvalidClass, $invalidClassContext);
    } catch (InvalidArgumentException $e) {
        $invalidClassResult = array(
            'case'            => 'invalid_class_check',
            'status'          => 'expected_exception',
            'exception_class' => get_class($e),
            'message'         => $e->getMessage(),
        );
    }

    $results[] = $invalidClassResult;

    // 輸出整體測試成功結果（保留中文與易讀縮排）
    echo json_encode(
        array(
            'status'  => 'ok',
            'results' => $results,
        ),
        JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT
    );
} catch (Throwable $e) {
    // 捕捉非預期的執行期錯誤或資料庫例外，回傳 500 與錯誤訊息
    http_response_code(500);
    echo json_encode(
        array(
            'status'  => 'error',
            'message' => $e->getMessage(),
        ),
        JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT
    );
}