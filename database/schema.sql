-- =============================================================================
-- FINOTE - DATABASE SCHEMA (v2, 2026-11)
-- Deadliners Team
--
-- Money model (the one rule everything follows):
--   An account balance is NEVER stored. It is always computed from history:
--
--   balance = initial_balance
--           + income                - expense            (transactions)
--           + adjustment (signed)                        (transactions, reconciliations)
--           + transfers in          - transfers out      (transfers; fee is a linked expense)
--           - savings deposits      + savings withdrawals (savings_entries with account)
--           + debt borrowed         - debt repaid        (debt_entries with account)
--           - money lent            + receivable collected
--
--   Only rows dated on or before "today" count toward the current balance;
--   rows dated in the future are shown as "Scheduled".
--
--   Income / expense reports, budgets and charts read ONLY transactions of type
--   'income' / 'expense'. Transfers, savings and debts move money between places;
--   they are never counted as income or spending.
--
--   An account can be in another currency (account_currency). Its history is then kept in that
--   currency (foreign_amounts) and transactions.amount / transfers.amount hold what each entry was
--   worth in rupiah, so budgets and reports keep adding up. See app/currency.php.
-- =============================================================================

CREATE DATABASE IF NOT EXISTS finote CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE finote;

SET FOREIGN_KEY_CHECKS = 0;
DROP TABLE IF EXISTS form_keys, hyperliquid_links, foreign_amounts, account_currency, exchange_rates, ai_grants, usernames, google_accounts, reset_codes, remember_tokens, login_attempts, password_resets, debt_entries, debts, savings_entries,
                     savings_goals, budgets, transactions, transfers, categories, accounts, users;
SET FOREIGN_KEY_CHECKS = 1;

-- -----------------------------------------------------------------------------
-- Users
-- -----------------------------------------------------------------------------
CREATE TABLE users (
    id              INT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
    fullname        VARCHAR(100) NOT NULL,
    email           VARCHAR(150) NOT NULL,
    password        VARCHAR(255) NOT NULL,
    theme           ENUM('light','dark') NOT NULL DEFAULT 'light',
    last_login_at   DATETIME NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_users_email (email)
) ENGINE=InnoDB;

-- One-time password reset links (only the SHA-256 hash of the token is stored).
CREATE TABLE password_resets (
    id          INT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
    user_id     INT UNSIGNED NOT NULL,
    token_hash  CHAR(64) NOT NULL,
    expires_at  DATETIME NOT NULL,
    used_at     DATETIME NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_reset_token (token_hash),
    CONSTRAINT fk_resets_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- "Remember me" sign-ins: the cookie holds selector.validator; only the SHA-256 hash of the
-- validator is stored. fp ties a token to the password (a password change ends it).
CREATE TABLE remember_tokens (
    id              INT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
    user_id         INT UNSIGNED NOT NULL,
    selector        CHAR(24) NOT NULL,
    validator_hash  CHAR(64) NOT NULL,
    fp              CHAR(64) NOT NULL,
    expires_at      DATETIME NOT NULL,
    last_used_at    DATETIME NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_rt_selector (selector),
    KEY idx_rt_user (user_id),
    KEY idx_rt_expires (expires_at),
    CONSTRAINT fk_rt_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- "Forgot password" codes (6 digits, emailed): only a bcrypt hash is stored; attempts counts guesses.
CREATE TABLE reset_codes (
    id          INT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
    user_id     INT UNSIGNED NOT NULL,
    code_hash   VARCHAR(255) NOT NULL,
    attempts    TINYINT UNSIGNED NOT NULL DEFAULT 0,
    expires_at  DATETIME NOT NULL,
    used_at     DATETIME NULL,
    created_at  DATETIME NOT NULL,
    KEY idx_rc_user (user_id, created_at),
    KEY idx_rc_created (created_at),
    CONSTRAINT fk_rc_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- "Sign in with Google": a Google account (its "sub", an ID that never changes) connected to one user.
CREATE TABLE google_accounts (
    id             INT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
    user_id        INT UNSIGNED NOT NULL,
    google_sub     VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    email          VARCHAR(150) NOT NULL,
    created_at     DATETIME NOT NULL,
    last_login_at  DATETIME NULL,
    UNIQUE KEY uq_ga_sub (google_sub),
    UNIQUE KEY uq_ga_user (user_id),
    CONSTRAINT fk_ga_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Username: a short name to sign in with instead of the email address. Small letters, digits, "." and
-- "_", never an "@" (so it can't be mistaken for an email). An account without one has no row.
CREATE TABLE usernames (
    id          INT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
    user_id     INT UNSIGNED NOT NULL,
    username    VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    created_at  DATETIME NOT NULL,
    UNIQUE KEY uq_un_user (user_id),
    UNIQUE KEY uq_un_name (username),
    CONSTRAINT fk_un_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- AI apps the user allowed in (Settings -> AI, app/ai.php): one row per app. Only SHA-256 hashes of
-- the one-time code and the tokens are kept. The previous refresh token is remembered so an app
-- that missed the newest one can still refresh once, and so a stolen one is noticed.
CREATE TABLE ai_grants (
    id                 INT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
    user_id            INT UNSIGNED NOT NULL,
    client_key         CHAR(64) NOT NULL,          -- SHA-256 of the app's client_id
    client_name        VARCHAR(100) NOT NULL,
    redirect_uri       VARCHAR(255) NOT NULL,
    resource           VARCHAR(255) NOT NULL,      -- the /mcp address the tokens are for
    code_hash          CHAR(64) NULL,
    code_challenge     VARCHAR(128) NULL,          -- PKCE
    code_expires_at    DATETIME NULL,
    access_hash        CHAR(64) NULL,
    access_expires_at  DATETIME NULL,
    access_used_at     DATETIME NULL,
    refresh_hash       CHAR(64) NULL,
    prev_refresh_hash  CHAR(64) NULL,
    window_at          DATETIME NULL,              -- tool calls in the current 10 minutes
    window_calls       INT UNSIGNED NOT NULL DEFAULT 0,
    created_at         DATETIME NOT NULL,
    connected_at       DATETIME NULL,
    last_used_at       DATETIME NULL,
    UNIQUE KEY uq_ag_code (code_hash),
    UNIQUE KEY uq_ag_access (access_hash),
    UNIQUE KEY uq_ag_refresh (refresh_hash),
    KEY idx_ag_user (user_id),
    KEY idx_ag_prev (prev_refresh_hash),
    CONSTRAINT fk_ag_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- -----------------------------------------------------------------------------
-- Accounts: where money lives (bank, e-wallet, cash ...)
-- color = a key from the app palette (blue, sky, teal, green, amber, orange,
--         rose, pink, violet, slate), never a free hex value.
-- -----------------------------------------------------------------------------
CREATE TABLE accounts (
    id               INT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
    user_id          INT UNSIGNED NOT NULL,
    name             VARCHAR(80)  NOT NULL,
    type             ENUM('bank','ewallet','cash','investment','other') NOT NULL DEFAULT 'bank',
    initial_balance  DECIMAL(15,2) NOT NULL DEFAULT 0,
    color            VARCHAR(12)  NOT NULL DEFAULT 'green',
    note             VARCHAR(255) NULL,
    is_archived      TINYINT(1)   NOT NULL DEFAULT 0,
    created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_accounts_user (user_id),
    CONSTRAINT fk_accounts_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- -----------------------------------------------------------------------------
-- Categories (income / expense)
-- -----------------------------------------------------------------------------
CREATE TABLE categories (
    id          INT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
    user_id     INT UNSIGNED NOT NULL,
    name        VARCHAR(50) NOT NULL,
    type        ENUM('income','expense') NOT NULL,
    icon        VARCHAR(40) NOT NULL DEFAULT 'tag',
    color       VARCHAR(12) NOT NULL DEFAULT 'slate',
    is_system   TINYINT(1)  NOT NULL DEFAULT 0,   -- e.g. "Fees & charges" used by transfer fees
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_categories (user_id, type, name),
    CONSTRAINT fk_categories_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- -----------------------------------------------------------------------------
-- Transfers between two of the user's accounts
-- A fee (if any) is recorded as a linked expense transaction (transactions.transfer_id).
-- -----------------------------------------------------------------------------
CREATE TABLE transfers (
    id               INT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
    user_id          INT UNSIGNED NOT NULL,
    from_account_id  INT UNSIGNED NOT NULL,
    to_account_id    INT UNSIGNED NOT NULL,
    amount           DECIMAL(15,2) NOT NULL,
    description      VARCHAR(255) NULL,
    date             DATE NOT NULL,
    created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_transfers_user_date (user_id, date),
    CONSTRAINT fk_transfers_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_transfers_from FOREIGN KEY (from_account_id) REFERENCES accounts(id) ON DELETE CASCADE,
    CONSTRAINT fk_transfers_to   FOREIGN KEY (to_account_id)   REFERENCES accounts(id) ON DELETE CASCADE,
    CONSTRAINT chk_transfers_amount CHECK (amount > 0),
    CONSTRAINT chk_transfers_accounts CHECK (from_account_id <> to_account_id)
) ENGINE=InnoDB;

-- -----------------------------------------------------------------------------
-- Transactions: income, expense, and balance adjustments (reconciliation)
--   income / expense : amount > 0
--   adjustment       : amount is signed (+ or -), never part of income/expense reports
-- -----------------------------------------------------------------------------
CREATE TABLE transactions (
    id           INT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
    user_id      INT UNSIGNED NOT NULL,
    account_id   INT UNSIGNED NOT NULL,
    category_id  INT UNSIGNED NULL,
    transfer_id  INT UNSIGNED NULL,               -- set when this is a transfer fee
    type         ENUM('income','expense','adjustment') NOT NULL,
    amount       DECIMAL(15,2) NOT NULL,
    description  VARCHAR(255) NULL,
    date         DATE NOT NULL,
    created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_tx_user_date (user_id, date),
    KEY idx_tx_account (account_id),
    KEY idx_tx_category (category_id),
    CONSTRAINT fk_tx_user     FOREIGN KEY (user_id)     REFERENCES users(id)      ON DELETE CASCADE,
    CONSTRAINT fk_tx_account  FOREIGN KEY (account_id)  REFERENCES accounts(id)   ON DELETE CASCADE,
    CONSTRAINT fk_tx_category FOREIGN KEY (category_id) REFERENCES categories(id) ON DELETE SET NULL,
    CONSTRAINT fk_tx_transfer FOREIGN KEY (transfer_id) REFERENCES transfers(id)  ON DELETE CASCADE,
    CONSTRAINT chk_tx_amount CHECK (type = 'adjustment' OR amount > 0)
) ENGINE=InnoDB;

-- -----------------------------------------------------------------------------
-- Monthly budgets per expense category. "Spent" is always computed from transactions.
-- -----------------------------------------------------------------------------
CREATE TABLE budgets (
    id           INT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
    user_id      INT UNSIGNED NOT NULL,
    category_id  INT UNSIGNED NOT NULL,
    amount       DECIMAL(15,2) NOT NULL,
    year         SMALLINT UNSIGNED NOT NULL,
    month        TINYINT UNSIGNED NOT NULL,
    created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_budget (user_id, category_id, year, month),
    CONSTRAINT fk_budgets_user     FOREIGN KEY (user_id)     REFERENCES users(id)      ON DELETE CASCADE,
    CONSTRAINT fk_budgets_category FOREIGN KEY (category_id) REFERENCES categories(id) ON DELETE CASCADE,
    CONSTRAINT chk_budget_amount CHECK (amount > 0),
    CONSTRAINT chk_budget_month  CHECK (month BETWEEN 1 AND 12)
) ENGINE=InnoDB;

-- -----------------------------------------------------------------------------
-- Savings goals. The saved amount is always computed from savings_entries.
-- target_amount NULL = open-ended goal (e.g. a general savings pot).
-- -----------------------------------------------------------------------------
CREATE TABLE savings_goals (
    id             INT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
    user_id        INT UNSIGNED NOT NULL,
    name           VARCHAR(80) NOT NULL,
    target_amount  DECIMAL(15,2) NULL,
    target_date    DATE NULL,
    kept_in        VARCHAR(80) NULL,              -- where the money physically sits (Deposito, Reksa Dana ...)
    icon           VARCHAR(40) NOT NULL DEFAULT 'pig-money',
    color          VARCHAR(12) NOT NULL DEFAULT 'teal',
    note           VARCHAR(255) NULL,
    status         ENUM('active','completed','archived') NOT NULL DEFAULT 'active',
    completed_at   DATETIME NULL,
    created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_goals_user (user_id),
    CONSTRAINT fk_goals_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT chk_goal_target CHECK (target_amount IS NULL OR target_amount > 0)
) ENGINE=InnoDB;

-- deposit : money into the goal (from account_id when set: that account goes down)
-- withdraw: money out of the goal (to account_id when set: that account goes up)
-- account_id NULL = money that was already held outside Finote's accounts, or a
--                   move between two goals (paired entries share the same note).
CREATE TABLE savings_entries (
    id          INT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
    goal_id     INT UNSIGNED NOT NULL,
    user_id     INT UNSIGNED NOT NULL,
    account_id  INT UNSIGNED NULL,
    type        ENUM('deposit','withdraw') NOT NULL,
    amount      DECIMAL(15,2) NOT NULL,
    note        VARCHAR(255) NULL,
    date        DATE NOT NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_se_goal (goal_id),
    KEY idx_se_user_date (user_id, date),
    CONSTRAINT fk_se_goal    FOREIGN KEY (goal_id)    REFERENCES savings_goals(id) ON DELETE CASCADE,
    CONSTRAINT fk_se_user    FOREIGN KEY (user_id)    REFERENCES users(id)         ON DELETE CASCADE,
    CONSTRAINT fk_se_account FOREIGN KEY (account_id) REFERENCES accounts(id)      ON DELETE CASCADE,
    CONSTRAINT chk_se_amount CHECK (amount > 0)
) ENGINE=InnoDB;

-- -----------------------------------------------------------------------------
-- Debts (I owe someone) and receivables (someone owes me)
-- remaining = SUM(principal + addition) - SUM(payment), always computed.
-- -----------------------------------------------------------------------------
CREATE TABLE debts (
    id           INT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
    user_id      INT UNSIGNED NOT NULL,
    type         ENUM('debt','receivable') NOT NULL,
    person_name  VARCHAR(100) NOT NULL,
    description  VARCHAR(255) NULL,
    due_date     DATE NULL,
    status       ENUM('active','settled','cancelled') NOT NULL DEFAULT 'active',
    settled_at   DATE NULL,
    created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_debts_user (user_id, type, status),
    CONSTRAINT fk_debts_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Accounts that have history are never deleted by the app (only archived); the CASCADE
-- rules exist so that deleting a whole user account removes everything cleanly.
-- Effect on account_id (when set):
--   debt       principal/addition : + (cash received)   payment : - (cash paid back)
--   receivable principal/addition : - (cash lent out)   payment : + (cash collected)
CREATE TABLE debt_entries (
    id          INT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
    debt_id     INT UNSIGNED NOT NULL,
    user_id     INT UNSIGNED NOT NULL,
    kind        ENUM('principal','addition','payment') NOT NULL,
    amount      DECIMAL(15,2) NOT NULL,
    account_id  INT UNSIGNED NULL,
    note        VARCHAR(255) NULL,
    date        DATE NOT NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_de_debt (debt_id),
    KEY idx_de_user_date (user_id, date),
    CONSTRAINT fk_de_debt    FOREIGN KEY (debt_id)    REFERENCES debts(id)    ON DELETE CASCADE,
    CONSTRAINT fk_de_user    FOREIGN KEY (user_id)    REFERENCES users(id)    ON DELETE CASCADE,
    CONSTRAINT fk_de_account FOREIGN KEY (account_id) REFERENCES accounts(id) ON DELETE CASCADE,
    CONSTRAINT chk_de_amount CHECK (amount > 0)
) ENGINE=InnoDB;

-- -----------------------------------------------------------------------------
-- Money in other currencies (app/currency.php makes these three on first use as well)
-- -----------------------------------------------------------------------------
-- Accounts that are not in rupiah, with their starting balance in that currency.
CREATE TABLE account_currency (
    id          INT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
    account_id  INT UNSIGNED NOT NULL,
    user_id     INT UNSIGNED NOT NULL,
    currency    VARCHAR(10) NOT NULL,
    opening     DECIMAL(28,8) NOT NULL DEFAULT 0,
    created_at  DATETIME NOT NULL,
    UNIQUE KEY uq_ac_account (account_id),
    KEY idx_ac_user (user_id),
    CONSTRAINT fk_ac_account FOREIGN KEY (account_id) REFERENCES accounts(id) ON DELETE CASCADE,
    CONSTRAINT fk_ac_user    FOREIGN KEY (user_id)    REFERENCES users(id)    ON DELETE CASCADE
) ENGINE=InnoDB;

-- An entry's amount in such an account's own currency: for an income, expense or adjustment one row
-- (transaction_id), for a transfer one row per side that isn't rupiah (transfer_id + account_id).
CREATE TABLE foreign_amounts (
    id              INT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
    user_id         INT UNSIGNED NOT NULL,
    account_id      INT UNSIGNED NOT NULL,
    transaction_id  INT UNSIGNED NULL,
    transfer_id     INT UNSIGNED NULL,
    amount          DECIMAL(28,8) NOT NULL,
    UNIQUE KEY uq_fa_transaction (transaction_id),
    UNIQUE KEY uq_fa_transfer (transfer_id, account_id),
    KEY idx_fa_user (user_id),
    KEY idx_fa_account (account_id),
    CONSTRAINT fk_fa_user        FOREIGN KEY (user_id)        REFERENCES users(id)        ON DELETE CASCADE,
    CONSTRAINT fk_fa_account     FOREIGN KEY (account_id)     REFERENCES accounts(id)     ON DELETE CASCADE,
    CONSTRAINT fk_fa_transaction FOREIGN KEY (transaction_id) REFERENCES transactions(id) ON DELETE CASCADE,
    CONSTRAINT fk_fa_transfer    FOREIGN KEY (transfer_id)    REFERENCES transfers(id)    ON DELETE CASCADE
) ENGINE=InnoDB;

-- Rupiah for one unit: one row per currency and day. The row '*' only notes the last try.
CREATE TABLE exchange_rates (
    id          INT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
    currency    VARCHAR(10) NOT NULL,
    day         DATE NOT NULL,
    idr         DECIMAL(24,8) NOT NULL,
    source      VARCHAR(20) NOT NULL,
    fetched_at  DATETIME NOT NULL,
    UNIQUE KEY uq_er_day (currency, day)
) ENGINE=InnoDB;

-- The owner's Hyperliquid wallet (app/hyperliquid.php, also makes this on first use): only its public
-- address and the last balance read, as JSON. There is no key here: Finote can't trade or withdraw.
CREATE TABLE hyperliquid_links (
    id          INT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
    user_id     INT UNSIGNED NOT NULL,
    address     CHAR(42) NOT NULL,
    snapshot    TEXT NOT NULL,
    fetched_at  DATETIME NOT NULL,
    checked_at  DATETIME NOT NULL,
    created_at  DATETIME NOT NULL,
    UNIQUE KEY uq_hl_user (user_id),
    CONSTRAINT fk_hl_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Forms that were saved (app/forms.php, also makes this on first use): the form's own key and a hash of
-- what was in it, so a form that is sent again is not saved again. The row 'notes' holds the key that
-- locks what is typed but not saved yet on the user's devices.
CREATE TABLE form_keys (
    id          INT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
    user_id     INT UNSIGNED NOT NULL,
    form_key    VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    detail      VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    created_at  DATETIME NOT NULL,
    UNIQUE KEY uq_fk_form (user_id, form_key),
    CONSTRAINT fk_fk_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Failed sign-ins, for the brute-force brake (8 per email or IP per 15 minutes).
CREATE TABLE login_attempts (
    id            INT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
    email         VARCHAR(150) NOT NULL,
    ip            VARCHAR(45)  NOT NULL,
    attempted_at  DATETIME NOT NULL,
    KEY idx_la_email (email, attempted_at),
    KEY idx_la_ip (ip, attempted_at)
) ENGINE=InnoDB;
