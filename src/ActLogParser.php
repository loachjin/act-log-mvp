<?php

/**
 * 負責將 SQL 操作語句（INSERT / UPDATE / DELETE）解析為結構化資料，
 * 並比對 UPDATE 前後的欄位變更。
 */
class ActLogParser
{
    /**
     * 依 SQL 開頭關鍵字分派到對應的解析方法。
     *
     * @param string $sql    原始 SQL 語句
     * @param array  $oldRow 執行 UPDATE 前的舊資料列（若無可傳空陣列）
     * @return array|false 解析成功回傳結構化陣列，無法辨識或格式不符則回傳 false
     */
    public function parse($sql, array $oldRow = array())
    {
        $trimmedSql = trim((string)$sql);

        // 抓取開頭的 SQL 操作關鍵字（不分大小寫）
        if (!preg_match('/^(UPDATE|INSERT|DELETE)\b/i', $trimmedSql, $matches)) {
            return false;
        }

        $action = strtolower($matches[1]);

        switch ($action) {
            case 'update':
                return $this->parseUpdate($trimmedSql, $oldRow);
            case 'insert':
                return $this->parseInsert($trimmedSql);
            case 'delete':
                return $this->parseDelete($trimmedSql);
            default:
                return false;
        }
    }

    /**
     * 解析 UPDATE 語句，拆出資料表、SET 欄位、WHERE 條件，並過濾出實際有變動的欄位。
     *
     * @param string $updateSql
     * @param array  $oldRow
     * @return array|false
     */
    private function parseUpdate($updateSql, array $oldRow)
    {
        // 抓取 UPDATE <table_name> SET <set_part> WHERE <where_part>
        $pattern = '/UPDATE\s+([^\s]+)\s+SET\s+(.+?)\s+WHERE\s+(.+);?/is';
        if (!preg_match($pattern, $updateSql, $matches)) {
            return false;
        }

        // 清理反引號或引號，取得乾淨的資料表名稱
        $tableName = $this->cleanIdentifier($matches[1]);
        $setPart = $matches[2];
        $wherePart = $matches[3];

        // 逐一擷取 SET 區段的「欄位 = 值」，同時保留引號內可能包含的逗號
        $newData = array();
        $setPattern = '/(\w+)\s*=\s*(\'(?:[^\']|\'\')*\'|"(?:[^"]|\"\")*"|[^,]+)/';
        preg_match_all($setPattern, $setPart, $setMatches, PREG_SET_ORDER);

        foreach ($setMatches as $match) {
            $column = $this->cleanIdentifier($match[1]);
            // 去除值前後多餘的空白與單雙引號
            $value = trim($match[2], " '\"");
            $newData[$column] = $value;
        }

        // 解析 WHERE 條件，並比對新舊值找出真正有變動的欄位
        $whereClause = $this->parseWherePart($wherePart);
        $filteredOldData = array();
        $filteredNewData = array();

        foreach ($newData as $column => $newValue) {
            $diff = $this->diffFieldValue($column, $newValue, $oldRow);
            if ($diff === null) {
                continue;
            }

            $filteredOldData[$column] = $diff['old'];
            $filteredNewData[$column] = $diff['new'];
        }

        return array(
            'action' => 'update',
            'table_name' => $tableName,
            'old_data' => $filteredOldData,
            'new_data' => $filteredNewData,
            'where_clause' => $whereClause,
        );
    }

    /**
     * 比對單一欄位在 UPDATE 前後的差異；若無實質變更則回傳 null。
     *
     * @param string $column
     * @param mixed  $newValue
     * @param array  $oldRow
     * @return array|null
     */
    private function diffFieldValue($column, $newValue, array $oldRow)
    {
        $hasOld = array_key_exists($column, $oldRow);
        $oldValue = $hasOld ? $oldRow[$column] : null;

        // 若外部未提供此欄位的舊資料，直接記錄新值
        if (!$hasOld) {
            return array(
                'old' => null,
                'new' => $newValue,
            );
        }

        $isOldEmpty = ($oldValue === null || $oldValue === '');
        $isNewEmpty = ($newValue === null || $newValue === '');

        // 舊值與新值皆為空（null 或空字串），視為沒有變更
        if ($isOldEmpty && $isNewEmpty) {
            return null;
        }

        // 原先為空，現在填入新值：舊值以「—」標示
        if ($isOldEmpty && !$isNewEmpty) {
            return array(
                'old' => '—',
                'new' => $newValue,
            );
        }

        // 原先有值，現在被清空：新值以「—」標示
        if (!$isOldEmpty && $isNewEmpty) {
            return array(
                'old' => $oldValue,
                'new' => '—',
            );
        }

        // 兩者皆為數值時以浮點數比較（避免 '1' 與 '1.0' 被誤判為變更）
        if (is_numeric($oldValue) && is_numeric($newValue)) {
            if ((float)$oldValue === (float)$newValue) {
                return null;
            }
        } elseif (trim((string)$oldValue) === (string)$newValue) {
            return null;
        }

        return array(
            'old' => $oldValue,
            'new' => $newValue,
        );
    }

    /**
     * 解析 INSERT INTO ... VALUES ... 語句，將欄位與對應數值組合成關聯陣列。
     *
     * @param string $insertSql
     * @return array|false
     */
    private function parseInsert($insertSql)
    {
        // 抓取 INSERT INTO <table_name> (<columns>) VALUES (<values>)
        $pattern = '/INSERT\s+INTO\s+([^\s]+)\s*\((.+?)\)\s*VALUES\s*\((.+)\);?/is';
        if (!preg_match($pattern, $insertSql, $matches)) {
            return false;
        }

        $tableName = $this->cleanIdentifier($matches[1]);
        // 拆出所有目標欄位名稱並去除引號與空白
        $columns = array_map(
            function ($col) {
                return $this->cleanIdentifier($col);
            },
            explode(',', $matches[2])
        );
        $valuesStr = trim($matches[3]);

        // 逐字掃描 VALUES 字串：只有在單引號外（$inQuotes === false）遇到逗號才視為分隔
        $values = array();
        $buffer = '';
        $inQuotes = false;
        $length = strlen($valuesStr);

        for ($i = 0; $i < $length; $i++) {
            $char = $valuesStr[$i];
            // 忽略被反斜線跳脫的單引號（\'）
            if ($char === "'" && ($i === 0 || $valuesStr[$i - 1] !== '\\')) {
                $inQuotes = !$inQuotes;
            }

            if ($char === ',' && !$inQuotes) {
                $values[] = trim($buffer, " '\"");
                $buffer = '';
                continue;
            }

            $buffer .= $char;
        }

        // 處理最後一組數值
        if ($buffer !== '') {
            $values[] = trim($buffer, " '\"");
        }

        // 欄位數與數值數必須一致，否則視為無法正確對應
        if (count($columns) !== count($values)) {
            return false;
        }

        $newData = array_combine($columns, $values);

        // 若欄位值為 JSON 陣列字串（以 [...] 包覆），嘗試解碼為陣列方便後續儲存或檢視
        foreach ($newData as $key => $val) {
            if (is_string($val) && strlen($val) > 1 && $val[0] === '[' && substr($val, -1) === ']') {
                $decoded = json_decode($val, true);
                if (json_last_error() === JSON_ERROR_NONE) {
                    $newData[$key] = $decoded;
                }
            }
        }

        return array(
            'action' => 'insert',
            'table_name' => $tableName,
            'old_data' => array(),
            'new_data' => $newData,
            'where_clause' => array(),
        );
    }

    /**
     * 解析 DELETE FROM ... WHERE ... 語句，擷取目標資料表與查詢條件。
     *
     * @param string $deleteSql
     * @return array|false
     */
    private function parseDelete($deleteSql)
    {
        $pattern = '/DELETE\s+FROM\s+([^\s]+)\s+WHERE\s+(.+);?/is';
        if (!preg_match($pattern, $deleteSql, $matches)) {
            return false;
        }

        return array(
            'action' => 'delete',
            'table_name' => $this->cleanIdentifier($matches[1]),
            'old_data' => array(),
            'new_data' => array(),
            'where_clause' => $this->parseWherePart($matches[2]),
        );
    }

    /**
     * 解析 WHERE 條件區塊，支援以 AND 串接的基本運算子（=, !=, IN, LIKE, BETWEEN）。
     *
     * @param string $wherePart
     * @return array
     */
    private function parseWherePart($wherePart)
    {
        // 先以不分大小寫的 AND 切割多個條件
        $parts = preg_split('/\s+AND\s+/i', $wherePart);
        $result = array();

        foreach ($parts as $part) {
            if (preg_match('/(\w+)\s*(=|!=|IN|LIKE|BETWEEN)\s*(.+)/i', trim($part), $matches)) {
                $column = $this->cleanIdentifier($matches[1]);
                $operator = strtoupper($matches[2]);
                $value = trim($matches[3], " '\"");

                // IN 條件轉為值清單陣列；BETWEEN 條件拆為上下界陣列
                if ($operator === 'IN') {
                    $value = array_map(
                        function ($item) {
                            return trim($item, " '\"()");
                        },
                        explode(',', trim($value, '()'))
                    );
                } elseif ($operator === 'BETWEEN') {
                    $value = array_map(
                        function ($item) {
                            return trim($item, " '\"");
                        },
                        preg_split('/\s+AND\s+/i', $value)
                    );
                }

                $result[$column] = array(
                    'op' => $operator,
                    'value' => $value,
                );
            }
        }

        return $result;
    }

    /**
     * 去除識別字（資料表名、欄位名）前後的空白與引號字元。
     *
     * @param string $identifier
     * @return string
     */
    private function cleanIdentifier($identifier)
    {
        return trim($identifier, " `\"");
    }
}