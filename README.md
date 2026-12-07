# act-log-mvp

一個以 PHP、MySQL 與 Docker 構的操作日誌（Activity Log）MVP 專案，用於將 `INSERT`、`UPDATE`、`DELETE` SQL 語句解析為結構化資料，並結合操作上下文寫入 `act_log` 資料表。

## 專案特色與架構設計

本專案將「SQL 語句解析」、「資料庫連線建立」與「操作日誌寫入與防呆驗證」拆分為獨立元件，保持職責單一與可維護性：

* **`src/ActLogParser.php`**：負責解析 SQL 語句，抽取 `action`、`table_name`、`old_data`、`new_data` 與 `where_clause` 等結構化資訊。
* **`src/ActLogger.php`**：負責驗證必要上下文與欄位規範、自動對應 `sub_ctrl_id`、將陣列編碼為 UTF-8 JSON，並透過 PDO 預處理語句寫入 `act_log`。
* **`src/db.php`**：提供 `createActDbConnection()` 函式，優先由環境變數（`DB_HOST`、`DB_PORT`、`DB_NAME`、`DB_USER`、`DB_PASS`）讀取連線設定，未設定時回退至本機 Docker 預設值。
* **`src/public/test-logger.php`**：提供 CRUD 寫入與例外防呆驗證入口，以 JSON 格式回傳各測試案例執行結果。
* **`sql/schema.sql`**：提供 `act_mvp` 資料庫與 `act_log` 資料表的建表 SQL 與索引定義。

## 資料表與欄位規範

### 1. 動作類型與 `sub_ctrl_id` 對應

若未明確指定合法的 `sub_ctrl_id`，`ActLogger` 會依解析出的 `action` 自動對應：

| `action` | `sub_ctrl_id` | 說明 |
| :--- | :---: | :--- |
| `insert` | `1` | 新增資料 |
| `update` | `2` | 更新資料 |
| `delete` | `3` | 刪除資料 |

### 2. 操作者身分短碼（`class`）

`class` 欄位統一使用小寫短碼規範，寫入前會進行去空白、轉小寫與白名單驗證（允許空字串 `''` 或以下三種代碼，其餘拋出 `InvalidArgumentException`）：

| 短碼常數 | 值 | 角色說明 |
| :--- | :--- | :--- |
| `ActLogger::CLASS_MEMBER` | `mem` | 會員 |
| `ActLogger::CLASS_AGENT` | `ag` | 代理 |
| `ActLogger::CLASS_ADMIN` | `admin` | 管理者 |

### 3. 核心欄位與防呆規則

* **`ctrl_id`（必填整數）**：缺少或非整數時拋出 `InvalidArgumentException`。
* **`sub_ctrl_id`（1～3 整數）**：未提供時依 `action` 自動決定；超出 `1～3` 範圍時拋出 `InvalidArgumentException`。
* **`user_id`（選填整數）**：未提供或無效時預設為 `0`。
* **`old_data` / `new_data` / `where_clause`**：以 `JSON_UNESCAPED_UNICODE` 編碼為 JSON 字串存入資料表。
* **`new_date` / `new_time`**：未指定時預設採用伺服器當日日期（`Y-m-d`）與時間（`H:i:s`）。

## 環境啟動與測試驗證

1. **啟動 Docker 容器**：在專案根目錄啟動 PHP / Web 與 MySQL 服務（例如 `docker compose up -d`）。
2. **匯入建表 SQL**：執行 `sql/schema.sql` 建立 `act_mvp` 資料庫與 `act_log` 資料表：
   ```bash
   docker exec -i <你的_mysql_容器名稱> mysql -u<帳號> -p<密碼> < sql/schema.sql
   ```
   （也可直接在 HeidiSQL 等資料庫管理工具開啟 `sql/schema.sql` 執行。）
3. **執行測試腳本**：開啟 `test-logger.php` 端點檢視 JSON 測試輸出，確認：
   * `insert`、`update`、`delete` 三種操作皆回傳 `ok` 並取得新的 `inserted_id`。
   * `missing_ctrl_id_check` 拋出 `InvalidArgumentException`。
   * `invalid_class_check` 拋出 `InvalidArgumentException`。
4. **抽查資料庫**：於資料庫管理工具查看 `act_log` 資料表，確認 `ctrl_id`、`sub_ctrl_id`、`class`（`admin` / `ag` / `mem`）與 JSON 欄位內容皆符合預期。