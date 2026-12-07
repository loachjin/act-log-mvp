<?php

/**
 * 負責將 ActLogParser 解析出的結構化資料寫入 act_mvp.act_log 資料表。
 */
class ActLogger
{
    public const CLASS_MEMBER = 'mem';
    public const CLASS_AGENT  = 'ag';
    public const CLASS_ADMIN  = 'admin';

    /** @var PDO */
    private $pdo;

    /** @var array<string, int> */
    private static $actionSubCtrlMap = array(
        'insert' => 1,
        'update' => 2,
        'delete' => 3,
    );

    /** @var array<int, string> */
    private static $allowedClasses = array(
        self::CLASS_MEMBER,
        self::CLASS_AGENT,
        self::CLASS_ADMIN,
    );

    /**
     * @param PDO $pdo 已連線至 act_mvp 資料庫的 PDO 實例
     */
    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    /**
     * 將解析後的動作紀錄寫入 act_log。
     *
     * @param array $parsedData ActLogParser::parse() 的回傳陣列
     * @param array $context    操作上下文資訊（ctrl_id 必填整數，其餘選填）
     * @return string 新寫入資料列的 lastInsertId
     * @throws InvalidArgumentException|PDOException
     */
    public function log(array $parsedData, array $context = array())
    {
        if (empty($parsedData['action']) || empty($parsedData['table_name'])) {
            throw new InvalidArgumentException('解析資料缺少 action 或 table_name');
        }

        $ctrlId = $this->resolveRequiredInt($context, 'ctrl_id', '缺少有效的 ctrl_id（必須為整數）');
        $subCtrlId = $this->resolveSubCtrlId($parsedData, $context);
        $userId = $this->resolveOptionalInt($context, 'user_id', 0);
        $class = $this->resolveClass($context);

        $oldData = isset($parsedData['old_data']) ? $parsedData['old_data'] : array();
        $newData = isset($parsedData['new_data']) ? $parsedData['new_data'] : array();
        $whereClause = isset($parsedData['where_clause']) ? $parsedData['where_clause'] : array();

        $sql = 'INSERT INTO `act_log` (
            `ctrl_id`,
            `sub_ctrl_id`,
            `user_id`,
            `account`,
            `class`,
            `action`,
            `table_name`,
            `old_data`,
            `new_data`,
            `where_clause`,
            `client_ip`,
            `host`,
            `path`,
            `new_date`,
            `new_time`
        ) VALUES (
            :ctrl_id,
            :sub_ctrl_id,
            :user_id,
            :account,
            :class,
            :action,
            :table_name,
            :old_data,
            :new_data,
            :where_clause,
            :client_ip,
            :host,
            :path,
            :new_date,
            :new_time
        )';

        $stmt = $this->pdo->prepare($sql);

        $stmt->execute(array(
            ':ctrl_id'      => $ctrlId,
            ':sub_ctrl_id'  => $subCtrlId,
            ':user_id'      => $userId,
            ':account'      => isset($context['account']) ? (string)$context['account'] : '',
            ':class'        => $class,
            ':action'       => (string)$parsedData['action'],
            ':table_name'   => (string)$parsedData['table_name'],
            ':old_data'     => $this->encodeJson($oldData),
            ':new_data'     => $this->encodeJson($newData),
            ':where_clause' => $this->encodeJson($whereClause),
            ':client_ip'    => isset($context['client_ip']) ? (string)$context['client_ip'] : '',
            ':host'         => isset($context['host']) ? (string)$context['host'] : '',
            ':path'         => isset($context['path']) ? (string)$context['path'] : '',
            ':new_date'     => isset($context['new_date']) ? (string)$context['new_date'] : date('Y-m-d'),
            ':new_time'     => isset($context['new_time']) ? (string)$context['new_time'] : date('H:i:s'),
        ));

        return $this->pdo->lastInsertId();
    }

    /**
     * 解析並驗證操作者身分欄位 class（僅允許 mem / ag / admin 或空字串）。
     *
     * @param array $context
     * @return string
     * @throws InvalidArgumentException
     */
    private function resolveClass(array $context)
    {
        if (!isset($context['class']) || $context['class'] === null) {
            return '';
        }

        if (!is_string($context['class']) && !is_numeric($context['class'])) {
            throw new InvalidArgumentException('class 必須為字串或空值');
        }

        // 統一去除前後空白並轉小寫，避免大小寫與空白造成查詢落差
        $normalized = strtolower(trim((string)$context['class']));

        if ($normalized === '') {
            return '';
        }

        if (!in_array($normalized, self::$allowedClasses, true)) {
            throw new InvalidArgumentException(
                sprintf(
                    '不支援的 class 值：%s（僅允許 %s）',
                    $normalized,
                    implode(', ', self::$allowedClasses)
                )
            );
        }

        return $normalized;
    }

    /**
     * 取得必填整數欄位，無效時拋出例外。
     *
     * @param array  $context
     * @param string $key
     * @param string $errorMessage
     * @return int
     * @throws InvalidArgumentException
     */
    private function resolveRequiredInt(array $context, $key, $errorMessage)
    {
        if (
            !isset($context[$key])
            || $context[$key] === ''
            || is_bool($context[$key])
            || filter_var($context[$key], FILTER_VALIDATE_INT) === false
        ) {
            throw new InvalidArgumentException($errorMessage);
        }

        return (int)$context[$key];
    }

    /**
     * 取得選填整數欄位，未提供或無效時回傳預設值。
     *
     * @param array  $context
     * @param string $key
     * @param int    $default
     * @return int
     */
    private function resolveOptionalInt(array $context, $key, $default)
    {
        if (
            !isset($context[$key])
            || $context[$key] === ''
            || is_bool($context[$key])
            || filter_var($context[$key], FILTER_VALIDATE_INT) === false
        ) {
            return (int)$default;
        }

        return (int)$context[$key];
    }

    /**
     * 決定 sub_ctrl_id（1=新增, 2=更新, 3=刪除）。
     *
     * @param array $parsedData
     * @param array $context
     * @return int
     * @throws InvalidArgumentException
     */
    private function resolveSubCtrlId(array $parsedData, array $context)
    {
        if (
            isset($context['sub_ctrl_id'])
            && $context['sub_ctrl_id'] !== ''
            && !is_bool($context['sub_ctrl_id'])
            && filter_var($context['sub_ctrl_id'], FILTER_VALIDATE_INT) !== false
        ) {
            $subCtrlId = (int)$context['sub_ctrl_id'];
            if ($subCtrlId >= 1 && $subCtrlId <= 3) {
                return $subCtrlId;
            }
            throw new InvalidArgumentException('sub_ctrl_id 必須介於 1 到 3 之間');
        }

        $actionKey = strtolower((string)$parsedData['action']);
        if (isset(self::$actionSubCtrlMap[$actionKey])) {
            return self::$actionSubCtrlMap[$actionKey];
        }

        throw new InvalidArgumentException('無法決定有效的 sub_ctrl_id（需為 1~3 或對應 insert/update/delete）');
    }

    /**
     * 將陣列轉為 UTF-8 JSON 字串。
     *
     * @param mixed $data
     * @return string
     */
    private function encodeJson($data)
    {
        $encoded = json_encode($data, JSON_UNESCAPED_UNICODE);
        if ($encoded === false) {
            return '[]';
        }

        return $encoded;
    }
}