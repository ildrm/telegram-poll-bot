<?php
/**
 * Telegram Poll Bot - Complete Single File Implementation
 *
 * A production-grade Telegram bot for creating and managing rich, customizable polls
 * with reliable vote tracking, live results, expiration handling, quiz mode,
 * inline sharing and CSV export.
 *
 * Architecture note:
 *   Polls are rendered as a bot message + inline-keyboard of option buttons, and
 *   voting happens via callback queries. This is what makes vote tracking, revote
 *   enforcement, anonymity control, multiple answers, quiz mode and inline sharing
 *   all work uniformly (Telegram's native sendPoll cannot do tracking + anonymity +
 *   inline sharing at the same time).
 *
 * Requirements:
 * - PHP 8.0+
 * - SQLite3 extension
 * - cURL extension
 *
 * @version 2.0.0
 */

declare(strict_types=1);

// ============================================================================
// CONFIGURATION & CONSTANTS
// ============================================================================

// Prefer the BOT_TOKEN environment variable; fall back to the placeholder.
$envToken = getenv('BOT_TOKEN');
define('BOT_TOKEN', ($envToken !== false && $envToken !== '') ? $envToken : 'YOUR_BOT_TOKEN_HERE');
define('API_URL', 'https://api.telegram.org/bot' . BOT_TOKEN . '/');

const TIMEZONE = 'Europe/Istanbul'; // UTC+3
const DB_FILE = __DIR__ . '/polls.db';

// Telegram limits
const MAX_QUESTION_LEN = 300;
const MAX_OPTION_LEN = 100;
const MAX_OPTIONS = 10;
const MIN_OPTIONS = 2;

// Network
const HTTP_TIMEOUT = 50;        // seconds (long poll uses 30s server-side timeout)
const HTTP_CONNECT_TIMEOUT = 10;

// Callback data prefixes (keep under 64 bytes total)
const CB_CREATE_POLL = 'create_poll';
const CB_CANCEL = 'cancel';
const CB_MYPOLLS = 'mypolls';
const CB_TGL_REVOTE = 'tgl_revote';
const CB_TGL_NOTIFY = 'tgl_notify';
const CB_TGL_ANON = 'tgl_anon';
const CB_TGL_MULTI = 'tgl_multi';
const CB_TGL_QUIZ = 'tgl_quiz';
const CB_SET_EXPIRY = 'set_expiry';
const CB_QUIZ_CORRECT = 'qc_';     // qc_<index>
const CB_SAVE = 'save';
const CB_VIEW = 'view_';           // view_<pollId>
const CB_VOTE = 'vote_';           // vote_<pollId>_<optionIndex>
const CB_SHARE = 'share_';         // share_<pollId>
const CB_RESULTS = 'res_';         // res_<pollId>
const CB_CLOSE = 'close_';         // close_<pollId>
const CB_REOPEN = 'reopen_';       // reopen_<pollId>
const CB_DELETE = 'del_';          // del_<pollId>
const CB_DELCONFIRM = 'delok_';    // delok_<pollId>
const CB_EDIT = 'edit_';           // edit_<pollId>
const CB_EDITQ = 'editq_';         // editq_<pollId>
const CB_EDITO = 'edito_';         // edito_<pollId>
const CB_EXPORT = 'exp_';          // exp_<pollId>
const CB_VOTERS = 'voters_';       // voters_<pollId>

// User states
const STATE_AWAITING_QUESTION = 'awaiting_question';
const STATE_AWAITING_OPTIONS = 'awaiting_options';
const STATE_AWAITING_SETTINGS = 'awaiting_settings';
const STATE_AWAITING_EXPIRY = 'awaiting_expiry';
const STATE_AWAITING_MAX_VOTES = 'awaiting_max_votes';
const STATE_AWAITING_QUIZ_EXPLANATION = 'awaiting_quiz_explanation';
const STATE_AWAITING_EDIT_QUESTION = 'awaiting_edit_question';
const STATE_AWAITING_EDIT_OPTIONS = 'awaiting_edit_options';

// Poll status
const POLL_ACTIVE = 'active';
const POLL_EXPIRED = 'expired';
const POLL_CLOSED = 'closed';

// Set timezone
date_default_timezone_set(TIMEZONE);

// ============================================================================
// DATABASE INITIALIZATION
// ============================================================================

/**
 * Initialize SQLite database and create all necessary tables
 */
function initDatabase(): SQLite3 {
    $db = new SQLite3(DB_FILE);
    $db->enableExceptions(true);

    // Cascades only work when foreign_keys is ON; busy_timeout avoids "database is locked".
    $db->exec("PRAGMA foreign_keys = ON");
    $db->exec("PRAGMA busy_timeout = 5000");
    $db->exec("PRAGMA journal_mode = WAL");

    // Users table
    $db->exec("
        CREATE TABLE IF NOT EXISTS users (
            user_id INTEGER PRIMARY KEY,
            username TEXT,
            first_name TEXT,
            last_name TEXT,
            created_at TEXT DEFAULT CURRENT_TIMESTAMP
        )
    ");

    // Polls table
    $db->exec("
        CREATE TABLE IF NOT EXISTS polls (
            poll_id INTEGER PRIMARY KEY AUTOINCREMENT,
            creator_id INTEGER NOT NULL,
            question TEXT NOT NULL,
            allow_revote INTEGER DEFAULT 0,
            is_anonymous INTEGER DEFAULT 1,
            allows_multiple INTEGER DEFAULT 0,
            is_quiz INTEGER DEFAULT 0,
            correct_option_index INTEGER,
            quiz_explanation TEXT,
            expiry_datetime TEXT,
            max_votes INTEGER,
            notify_on_max INTEGER DEFAULT 0,
            max_notified INTEGER DEFAULT 0,
            status TEXT DEFAULT 'active',
            closed_at TEXT,
            created_at TEXT DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (creator_id) REFERENCES users(user_id)
        )
    ");

    // Poll options table
    $db->exec("
        CREATE TABLE IF NOT EXISTS poll_options (
            option_id INTEGER PRIMARY KEY AUTOINCREMENT,
            poll_id INTEGER NOT NULL,
            option_text TEXT NOT NULL,
            option_index INTEGER NOT NULL,
            FOREIGN KEY (poll_id) REFERENCES polls(poll_id) ON DELETE CASCADE
        )
    ");

    // Votes table - UNIQUE prevents duplicate (poll,user,option) rows.
    $db->exec("
        CREATE TABLE IF NOT EXISTS votes (
            vote_id INTEGER PRIMARY KEY AUTOINCREMENT,
            poll_id INTEGER NOT NULL,
            user_id INTEGER NOT NULL,
            option_id INTEGER NOT NULL,
            voted_at TEXT DEFAULT CURRENT_TIMESTAMP,
            UNIQUE(poll_id, user_id, option_id),
            FOREIGN KEY (poll_id) REFERENCES polls(poll_id) ON DELETE CASCADE,
            FOREIGN KEY (option_id) REFERENCES poll_options(option_id) ON DELETE CASCADE
        )
    ");

    // Every chat/inline message a poll was rendered into, so results refresh everywhere.
    $db->exec("
        CREATE TABLE IF NOT EXISTS message_refs (
            ref_id INTEGER PRIMARY KEY AUTOINCREMENT,
            poll_id INTEGER NOT NULL,
            chat_id INTEGER,
            message_id INTEGER,
            inline_message_id TEXT,
            FOREIGN KEY (poll_id) REFERENCES polls(poll_id) ON DELETE CASCADE
        )
    ");

    // User states for conversation flow (temp_data carries edit context).
    $db->exec("
        CREATE TABLE IF NOT EXISTS user_states (
            user_id INTEGER PRIMARY KEY,
            current_state TEXT,
            temp_data TEXT,
            updated_at TEXT DEFAULT CURRENT_TIMESTAMP
        )
    ");

    // Temporary polls during creation
    $db->exec("
        CREATE TABLE IF NOT EXISTS temp_polls (
            user_id INTEGER PRIMARY KEY,
            question TEXT,
            options TEXT,
            allow_revote INTEGER DEFAULT 0,
            is_anonymous INTEGER DEFAULT 1,
            allows_multiple INTEGER DEFAULT 0,
            is_quiz INTEGER DEFAULT 0,
            correct_option_index INTEGER,
            quiz_explanation TEXT,
            expiry_datetime TEXT,
            max_votes INTEGER,
            notify_on_max INTEGER DEFAULT 0,
            updated_at TEXT DEFAULT CURRENT_TIMESTAMP
        )
    ");

    // Indexes
    $db->exec("CREATE INDEX IF NOT EXISTS idx_votes_poll ON votes(poll_id)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_votes_option ON votes(option_id)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_votes_user ON votes(poll_id, user_id)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_polls_creator ON polls(creator_id)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_polls_status ON polls(status, expiry_datetime)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_options_poll ON poll_options(poll_id)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_refs_poll ON message_refs(poll_id)");

    return $db;
}

// ============================================================================
// SMALL HELPERS
// ============================================================================

/** HTML-escape for Telegram HTML parse mode. */
function esc(?string $s): string {
    return htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8');
}

/** Truncate (multibyte safe) for compact display. */
function truncate(string $s, int $len): string {
    return mb_strlen($s) > $len ? mb_substr($s, 0, $len - 1) . '…' : $s;
}

// ============================================================================
// TELEGRAM API HELPERS
// ============================================================================

/**
 * Make a request to Telegram Bot API (with timeouts and 429 backoff).
 */
function apiRequest(string $method, array $params = [], int $retries = 2): array|false {
    $url = API_URL . $method;

    for ($attempt = 0; $attempt <= $retries; $attempt++) {
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($params));
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
        curl_setopt($ch, CURLOPT_TIMEOUT, HTTP_TIMEOUT);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, HTTP_CONNECT_TIMEOUT);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);
        curl_close($ch);

        if ($response === false) {
            error_log("API request error: $method - $curlErr");
            usleep(500000);
            continue;
        }

        $decoded = json_decode($response, true);

        // Rate limited: honor retry_after and try again.
        if ($httpCode === 429 && is_array($decoded)) {
            $wait = $decoded['parameters']['retry_after'] ?? 1;
            error_log("Rate limited on $method, waiting {$wait}s");
            sleep((int)$wait);
            continue;
        }

        if ($httpCode !== 200 || !is_array($decoded)) {
            error_log("API request failed: $method - HTTP $httpCode - " . substr((string)$response, 0, 200));
            return $decoded ?: false;
        }

        return $decoded;
    }

    return false;
}

/** Send a text message. */
function sendMessage(int $chatId, string $text, array $keyboard = null, string $parseMode = 'HTML'): array|false {
    $params = [
        'chat_id' => $chatId,
        'text' => $text,
        'parse_mode' => $parseMode,
        'disable_web_page_preview' => true,
    ];
    if ($keyboard !== null) {
        $params['reply_markup'] = $keyboard;
    }
    return apiRequest('sendMessage', $params);
}

/** Edit an existing message (by chat+message id). */
function editMessage(int $chatId, int $messageId, string $text, array $keyboard = null): array|false {
    $params = [
        'chat_id' => $chatId,
        'message_id' => $messageId,
        'text' => $text,
        'parse_mode' => 'HTML',
        'disable_web_page_preview' => true,
    ];
    if ($keyboard !== null) {
        $params['reply_markup'] = $keyboard;
    }
    return apiRequest('editMessageText', $params);
}

/** Edit a message identified by inline_message_id (inline-shared copies). */
function editInlineMessage(string $inlineMessageId, string $text, array $keyboard = null): array|false {
    $params = [
        'inline_message_id' => $inlineMessageId,
        'text' => $text,
        'parse_mode' => 'HTML',
        'disable_web_page_preview' => true,
    ];
    if ($keyboard !== null) {
        $params['reply_markup'] = $keyboard;
    }
    return apiRequest('editMessageText', $params);
}

/** Answer a callback query (toast / alert). */
function answerCallback(string $callbackId, string $text = '', bool $showAlert = false): array|false {
    if ($callbackId === '') {
        return false;
    }
    return apiRequest('answerCallbackQuery', [
        'callback_query_id' => $callbackId,
        'text' => $text,
        'show_alert' => $showAlert,
    ]);
}

/** Answer an inline query with a list of results. */
function answerInlineQuery(string $inlineQueryId, array $results): array|false {
    return apiRequest('answerInlineQuery', [
        'inline_query_id' => $inlineQueryId,
        'results' => $results,
        'cache_time' => 0,
        'is_personal' => true,
    ]);
}

/** Send a document (used for CSV export) via multipart upload. */
function sendDocument(int $chatId, string $filePath, string $fileName, string $caption = ''): array|false {
    $ch = curl_init(API_URL . 'sendDocument');
    $post = [
        'chat_id' => $chatId,
        'caption' => $caption,
        'parse_mode' => 'HTML',
        'document' => new CURLFile($filePath, 'text/csv', $fileName),
    ];
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $post);
    curl_setopt($ch, CURLOPT_TIMEOUT, HTTP_TIMEOUT);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, HTTP_CONNECT_TIMEOUT);
    $response = curl_exec($ch);
    curl_close($ch);
    return $response ? json_decode($response, true) : false;
}

// ============================================================================
// DATABASE HELPER FUNCTIONS
// ============================================================================

/** Save or update user information. */
function saveUser(SQLite3 $db, array $user): void {
    $stmt = $db->prepare("
        INSERT OR REPLACE INTO users (user_id, username, first_name, last_name)
        VALUES (:user_id, :username, :first_name, :last_name)
    ");
    $stmt->bindValue(':user_id', $user['id'], SQLITE3_INTEGER);
    $stmt->bindValue(':username', $user['username'] ?? null, SQLITE3_TEXT);
    $stmt->bindValue(':first_name', $user['first_name'] ?? null, SQLITE3_TEXT);
    $stmt->bindValue(':last_name', $user['last_name'] ?? null, SQLITE3_TEXT);
    $stmt->execute();
}

/** Get user's current state (+ edit context in 'data'). */
function getUserState(SQLite3 $db, int $userId): array|null {
    $stmt = $db->prepare("SELECT current_state, temp_data FROM user_states WHERE user_id = :user_id");
    $stmt->bindValue(':user_id', $userId, SQLITE3_INTEGER);
    $result = $stmt->execute()->fetchArray(SQLITE3_ASSOC);
    if (!$result) {
        return null;
    }
    return [
        'state' => $result['current_state'],
        'data' => $result['temp_data'] ? json_decode($result['temp_data'], true) : [],
    ];
}

/** Set user's current state with optional context data. */
function setUserState(SQLite3 $db, int $userId, string $state, array $data = []): void {
    $stmt = $db->prepare("
        INSERT OR REPLACE INTO user_states (user_id, current_state, temp_data, updated_at)
        VALUES (:user_id, :state, :data, datetime('now'))
    ");
    $stmt->bindValue(':user_id', $userId, SQLITE3_INTEGER);
    $stmt->bindValue(':state', $state, SQLITE3_TEXT);
    $stmt->bindValue(':data', json_encode($data), SQLITE3_TEXT);
    $stmt->execute();
}

/** Clear user's state and any in-progress draft. */
function clearUserState(SQLite3 $db, int $userId): void {
    $stmt = $db->prepare("DELETE FROM user_states WHERE user_id = :user_id");
    $stmt->bindValue(':user_id', $userId, SQLITE3_INTEGER);
    $stmt->execute();

    $stmt = $db->prepare("DELETE FROM temp_polls WHERE user_id = :user_id");
    $stmt->bindValue(':user_id', $userId, SQLITE3_INTEGER);
    $stmt->execute();
}

/** Get temporary poll draft. */
function getTempPoll(SQLite3 $db, int $userId): array|null {
    $stmt = $db->prepare("SELECT * FROM temp_polls WHERE user_id = :user_id");
    $stmt->bindValue(':user_id', $userId, SQLITE3_INTEGER);
    $result = $stmt->execute()->fetchArray(SQLITE3_ASSOC);
    if (!$result) {
        return null;
    }
    $result['options'] = $result['options'] ? json_decode($result['options'], true) : [];
    return $result;
}

/** Save temporary poll draft. */
function saveTempPoll(SQLite3 $db, int $userId, array $data): void {
    $stmt = $db->prepare("
        INSERT OR REPLACE INTO temp_polls
        (user_id, question, options, allow_revote, is_anonymous, allows_multiple, is_quiz,
         correct_option_index, quiz_explanation, expiry_datetime, max_votes, notify_on_max, updated_at)
        VALUES (:user_id, :question, :options, :allow_revote, :is_anonymous, :allows_multiple, :is_quiz,
                :correct, :explanation, :expiry, :max_votes, :notify, datetime('now'))
    ");
    $stmt->bindValue(':user_id', $userId, SQLITE3_INTEGER);
    $stmt->bindValue(':question', $data['question'] ?? null, SQLITE3_TEXT);
    $stmt->bindValue(':options', isset($data['options']) ? json_encode($data['options']) : null, SQLITE3_TEXT);
    $stmt->bindValue(':allow_revote', (int)($data['allow_revote'] ?? 0), SQLITE3_INTEGER);
    $stmt->bindValue(':is_anonymous', (int)($data['is_anonymous'] ?? 1), SQLITE3_INTEGER);
    $stmt->bindValue(':allows_multiple', (int)($data['allows_multiple'] ?? 0), SQLITE3_INTEGER);
    $stmt->bindValue(':is_quiz', (int)($data['is_quiz'] ?? 0), SQLITE3_INTEGER);
    $hasCorrect = isset($data['correct_option_index']) && $data['correct_option_index'] !== null;
    $stmt->bindValue(':correct', $hasCorrect ? (int)$data['correct_option_index'] : null, $hasCorrect ? SQLITE3_INTEGER : SQLITE3_NULL);
    $stmt->bindValue(':explanation', $data['quiz_explanation'] ?? null, SQLITE3_TEXT);
    $stmt->bindValue(':expiry', $data['expiry_datetime'] ?? null, SQLITE3_TEXT);
    $hasMax = isset($data['max_votes']) && $data['max_votes'] !== null;
    $stmt->bindValue(':max_votes', $hasMax ? (int)$data['max_votes'] : null, $hasMax ? SQLITE3_INTEGER : SQLITE3_NULL);
    $stmt->bindValue(':notify', (int)($data['notify_on_max'] ?? 0), SQLITE3_INTEGER);
    $stmt->execute();
}

/**
 * Finalize and save poll to database (transactional).
 */
function finalizePoll(SQLite3 $db, int $userId): int|false {
    $tempPoll = getTempPoll($db, $userId);
    if (!$tempPoll) {
        return false;
    }

    $db->exec('BEGIN');
    try {
        $stmt = $db->prepare("
            INSERT INTO polls (creator_id, question, allow_revote, is_anonymous, allows_multiple,
                is_quiz, correct_option_index, quiz_explanation, expiry_datetime, max_votes,
                notify_on_max, status)
            VALUES (:creator_id, :question, :allow_revote, :is_anonymous, :allows_multiple,
                :is_quiz, :correct, :explanation, :expiry, :max_votes, :notify, :status)
        ");
        $stmt->bindValue(':creator_id', $userId, SQLITE3_INTEGER);
        $stmt->bindValue(':question', $tempPoll['question'], SQLITE3_TEXT);
        $stmt->bindValue(':allow_revote', (int)$tempPoll['allow_revote'], SQLITE3_INTEGER);
        $stmt->bindValue(':is_anonymous', (int)$tempPoll['is_anonymous'], SQLITE3_INTEGER);
        $stmt->bindValue(':allows_multiple', (int)$tempPoll['allows_multiple'], SQLITE3_INTEGER);
        $stmt->bindValue(':is_quiz', (int)$tempPoll['is_quiz'], SQLITE3_INTEGER);
        $stmt->bindValue(':correct', $tempPoll['correct_option_index'], $tempPoll['correct_option_index'] === null ? SQLITE3_NULL : SQLITE3_INTEGER);
        $stmt->bindValue(':explanation', $tempPoll['quiz_explanation'], SQLITE3_TEXT);
        $stmt->bindValue(':expiry', $tempPoll['expiry_datetime'], SQLITE3_TEXT);
        $stmt->bindValue(':max_votes', $tempPoll['max_votes'], $tempPoll['max_votes'] === null ? SQLITE3_NULL : SQLITE3_INTEGER);
        $stmt->bindValue(':notify', (int)$tempPoll['notify_on_max'], SQLITE3_INTEGER);
        $stmt->bindValue(':status', POLL_ACTIVE, SQLITE3_TEXT);
        $stmt->execute();

        $pollId = $db->lastInsertRowID();

        foreach ($tempPoll['options'] as $index => $optionText) {
            $stmt = $db->prepare("
                INSERT INTO poll_options (poll_id, option_text, option_index)
                VALUES (:poll_id, :option_text, :option_index)
            ");
            $stmt->bindValue(':poll_id', $pollId, SQLITE3_INTEGER);
            $stmt->bindValue(':option_text', $optionText, SQLITE3_TEXT);
            $stmt->bindValue(':option_index', $index, SQLITE3_INTEGER);
            $stmt->execute();
        }

        $db->exec('COMMIT');
    } catch (Throwable $e) {
        $db->exec('ROLLBACK');
        error_log('finalizePoll failed: ' . $e->getMessage());
        return false;
    }

    clearUserState($db, $userId);
    return (int)$pollId;
}

/** Load a single poll row. */
function getPoll(SQLite3 $db, int $pollId): array|null {
    $stmt = $db->prepare("SELECT * FROM polls WHERE poll_id = :poll_id");
    $stmt->bindValue(':poll_id', $pollId, SQLITE3_INTEGER);
    $row = $stmt->execute()->fetchArray(SQLITE3_ASSOC);
    return $row ?: null;
}

/** Get poll statistics: poll row, options with counts, total votes. */
function getPollStats(SQLite3 $db, int $pollId): array|null {
    $poll = getPoll($db, $pollId);
    if (!$poll) {
        return null;
    }

    $stmt = $db->prepare("
        SELECT po.option_id, po.option_text, po.option_index, COUNT(v.vote_id) as vote_count
        FROM poll_options po
        LEFT JOIN votes v ON po.option_id = v.option_id
        WHERE po.poll_id = :poll_id
        GROUP BY po.option_id
        ORDER BY po.option_index
    ");
    $stmt->bindValue(':poll_id', $pollId, SQLITE3_INTEGER);
    $result = $stmt->execute();

    $options = [];
    $totalVotes = 0;
    while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
        $options[] = $row;
        $totalVotes += $row['vote_count'];
    }

    return ['poll' => $poll, 'options' => $options, 'total_votes' => $totalVotes];
}

/** Resolve an option_id from its index within a poll. */
function getOptionId(SQLite3 $db, int $pollId, int $index): int|null {
    $stmt = $db->prepare("SELECT option_id FROM poll_options WHERE poll_id = :p AND option_index = :i");
    $stmt->bindValue(':p', $pollId, SQLITE3_INTEGER);
    $stmt->bindValue(':i', $index, SQLITE3_INTEGER);
    $row = $stmt->execute()->fetchArray(SQLITE3_ASSOC);
    return $row ? (int)$row['option_id'] : null;
}

/** Get all polls created by a user with vote counts (single query, no N+1). */
function getUserPolls(SQLite3 $db, int $userId): array {
    $stmt = $db->prepare("
        SELECT p.poll_id, p.question, p.status, p.expiry_datetime, p.created_at,
               (SELECT COUNT(*) FROM votes v WHERE v.poll_id = p.poll_id) AS total_votes
        FROM polls p
        WHERE p.creator_id = :user_id
        ORDER BY p.created_at DESC
    ");
    $stmt->bindValue(':user_id', $userId, SQLITE3_INTEGER);
    $result = $stmt->execute();

    $polls = [];
    while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
        $polls[] = $row;
    }
    return $polls;
}

/** Record where a poll message lives so we can refresh it later. */
function addMessageRef(SQLite3 $db, int $pollId, ?int $chatId, ?int $messageId, ?string $inlineMessageId): void {
    $stmt = $db->prepare("
        INSERT INTO message_refs (poll_id, chat_id, message_id, inline_message_id)
        VALUES (:poll_id, :chat_id, :message_id, :inline_message_id)
    ");
    $stmt->bindValue(':poll_id', $pollId, SQLITE3_INTEGER);
    $stmt->bindValue(':chat_id', $chatId, $chatId === null ? SQLITE3_NULL : SQLITE3_INTEGER);
    $stmt->bindValue(':message_id', $messageId, $messageId === null ? SQLITE3_NULL : SQLITE3_INTEGER);
    $stmt->bindValue(':inline_message_id', $inlineMessageId, $inlineMessageId === null ? SQLITE3_NULL : SQLITE3_TEXT);
    $stmt->execute();
}

// ============================================================================
// VOTING
// ============================================================================

/** Get the option_ids a user has already voted for in a poll. */
function getUserVotes(SQLite3 $db, int $pollId, int $userId): array {
    $stmt = $db->prepare("SELECT option_id FROM votes WHERE poll_id = :p AND user_id = :u");
    $stmt->bindValue(':p', $pollId, SQLITE3_INTEGER);
    $stmt->bindValue(':u', $userId, SQLITE3_INTEGER);
    $res = $stmt->execute();
    $ids = [];
    while ($row = $res->fetchArray(SQLITE3_ASSOC)) {
        $ids[] = (int)$row['option_id'];
    }
    return $ids;
}

/**
 * Apply a vote. Returns a status: added | removed | changed | rejected | closed | error.
 */
function recordVote(SQLite3 $db, array $poll, int $userId, int $optionIndex): string {
    $pollId = (int)$poll['poll_id'];

    if ($poll['status'] !== POLL_ACTIVE) {
        return 'closed';
    }

    $optionId = getOptionId($db, $pollId, $optionIndex);
    if ($optionId === null) {
        return 'error';
    }

    $existing = getUserVotes($db, $pollId, $userId);
    $allowsMultiple = (int)$poll['allows_multiple'] === 1;
    $allowRevote = (int)$poll['allow_revote'] === 1;

    if ($allowsMultiple) {
        if (in_array($optionId, $existing, true)) {
            $stmt = $db->prepare("DELETE FROM votes WHERE poll_id = :p AND user_id = :u AND option_id = :o");
            $stmt->bindValue(':p', $pollId, SQLITE3_INTEGER);
            $stmt->bindValue(':u', $userId, SQLITE3_INTEGER);
            $stmt->bindValue(':o', $optionId, SQLITE3_INTEGER);
            $stmt->execute();
            return 'removed';
        }
        insertVote($db, $pollId, $userId, $optionId);
        return 'added';
    }

    // Single-answer
    if (empty($existing)) {
        insertVote($db, $pollId, $userId, $optionId);
        return 'added';
    }
    if (in_array($optionId, $existing, true)) {
        if ($allowRevote) {
            $stmt = $db->prepare("DELETE FROM votes WHERE poll_id = :p AND user_id = :u");
            $stmt->bindValue(':p', $pollId, SQLITE3_INTEGER);
            $stmt->bindValue(':u', $userId, SQLITE3_INTEGER);
            $stmt->execute();
            return 'removed';
        }
        return 'rejected';
    }
    // Different option chosen
    if ($allowRevote) {
        $stmt = $db->prepare("DELETE FROM votes WHERE poll_id = :p AND user_id = :u");
        $stmt->bindValue(':p', $pollId, SQLITE3_INTEGER);
        $stmt->bindValue(':u', $userId, SQLITE3_INTEGER);
        $stmt->execute();
        insertVote($db, $pollId, $userId, $optionId);
        return 'changed';
    }
    return 'rejected';
}

function insertVote(SQLite3 $db, int $pollId, int $userId, int $optionId): void {
    $stmt = $db->prepare("INSERT OR IGNORE INTO votes (poll_id, user_id, option_id) VALUES (:p, :u, :o)");
    $stmt->bindValue(':p', $pollId, SQLITE3_INTEGER);
    $stmt->bindValue(':u', $userId, SQLITE3_INTEGER);
    $stmt->bindValue(':o', $optionId, SQLITE3_INTEGER);
    $stmt->execute();
}

/** Check max-votes threshold and notify the creator once. */
function checkMaxVotesNotification(SQLite3 $db, int $pollId): void {
    $poll = getPoll($db, $pollId);
    if (!$poll || !$poll['notify_on_max'] || !$poll['max_votes'] || $poll['max_notified']) {
        return;
    }
    $stats = getPollStats($db, $pollId);
    if ($stats['total_votes'] >= (int)$poll['max_votes']) {
        $stmt = $db->prepare("UPDATE polls SET max_notified = 1 WHERE poll_id = :p");
        $stmt->bindValue(':p', $pollId, SQLITE3_INTEGER);
        $stmt->execute();

        $msg = "🔔 <b>Max votes reached!</b>\n\n";
        $msg .= "📊 " . esc($poll['question']) . "\n";
        $msg .= "Reached {$stats['total_votes']} / {$poll['max_votes']} votes.";
        sendMessage((int)$poll['creator_id'], $msg);
    }
}

// ============================================================================
// POLL RENDERING (message + inline keyboard)
// ============================================================================

/**
 * Build [text, keyboard] for a poll's public message.
 */
function renderPollContent(SQLite3 $db, int $pollId): array|null {
    $stats = getPollStats($db, $pollId);
    if (!$stats) {
        return null;
    }
    $poll = $stats['poll'];
    $total = $stats['total_votes'];

    $text = "📊 <b>" . esc($poll['question']) . "</b>\n";
    $badges = [];
    if ($poll['is_quiz']) $badges[] = '🧠 Quiz';
    if ($poll['allows_multiple']) $badges[] = '☑️ Multiple answers';
    if (!$poll['is_anonymous']) $badges[] = '👁 Public';
    if ($poll['status'] === POLL_CLOSED) $badges[] = '🔒 Closed';
    if ($poll['status'] === POLL_EXPIRED) $badges[] = '⏰ Expired';
    if ($badges) {
        $text .= "<i>" . implode(' · ', $badges) . "</i>\n";
    }
    $text .= "\n";

    foreach ($stats['options'] as $opt) {
        $pct = $total > 0 ? round(($opt['vote_count'] / $total) * 100, 1) : 0;
        $barLen = (int)($pct / 5);
        $bar = str_repeat('█', $barLen) . str_repeat('░', 20 - $barLen);
        $marker = '';
        if ($poll['is_quiz'] && $poll['status'] !== POLL_ACTIVE && (int)$poll['correct_option_index'] === (int)$opt['option_index']) {
            $marker = ' ✅';
        }
        $text .= esc($opt['option_text']) . $marker . "\n";
        $text .= "{$bar} {$pct}%  ({$opt['vote_count']})\n\n";
    }

    $text .= "👥 Total votes: <b>{$total}</b>";

    // Keyboard
    $rows = [];
    if ($poll['status'] === POLL_ACTIVE) {
        foreach ($stats['options'] as $opt) {
            $label = truncate($opt['option_text'], 40) . " (" . $opt['vote_count'] . ")";
            $rows[] = [['text' => $label, 'callback_data' => CB_VOTE . $pollId . '_' . $opt['option_index']]];
        }
    }
    $rows[] = [
        ['text' => '🔄 Refresh', 'callback_data' => CB_RESULTS . $pollId],
        ['text' => '📤 Share', 'switch_inline_query' => (string)$pollId],
    ];

    return [$text, ['inline_keyboard' => $rows]];
}

/** Refresh every rendered copy of a poll (DM, group, inline). */
function updatePollMessages(SQLite3 $db, int $pollId): void {
    $content = renderPollContent($db, $pollId);
    if (!$content) {
        return;
    }
    [$text, $keyboard] = $content;

    $stmt = $db->prepare("SELECT chat_id, message_id, inline_message_id FROM message_refs WHERE poll_id = :p");
    $stmt->bindValue(':p', $pollId, SQLITE3_INTEGER);
    $res = $stmt->execute();
    while ($ref = $res->fetchArray(SQLITE3_ASSOC)) {
        if (!empty($ref['inline_message_id'])) {
            editInlineMessage($ref['inline_message_id'], $text, $keyboard);
        } elseif (!empty($ref['chat_id']) && !empty($ref['message_id'])) {
            editMessage((int)$ref['chat_id'], (int)$ref['message_id'], $text, $keyboard);
        }
    }
}

// ============================================================================
// EXPIRATION
// ============================================================================

/** Check and update expired polls; notify creators with real results. */
function checkExpiredPolls(SQLite3 $db): void {
    $now = date('Y-m-d H:i:s');

    $stmt = $db->prepare("
        SELECT poll_id, creator_id
        FROM polls
        WHERE status = :status AND expiry_datetime IS NOT NULL AND expiry_datetime <= :now
    ");
    $stmt->bindValue(':status', POLL_ACTIVE, SQLITE3_TEXT);
    $stmt->bindValue(':now', $now, SQLITE3_TEXT);
    $result = $stmt->execute();

    $expired = [];
    while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
        $expired[] = $row;
    }

    foreach ($expired as $row) {
        $updateStmt = $db->prepare("UPDATE polls SET status = :status, closed_at = datetime('now') WHERE poll_id = :poll_id");
        $updateStmt->bindValue(':status', POLL_EXPIRED, SQLITE3_TEXT);
        $updateStmt->bindValue(':poll_id', $row['poll_id'], SQLITE3_INTEGER);
        $updateStmt->execute();

        updatePollMessages($db, (int)$row['poll_id']);
        $stats = getPollStats($db, (int)$row['poll_id']);
        sendPollClosedNotification((int)$row['creator_id'], $stats, 'Expired');
    }
}

/** Send a closed/expired notification with final results. */
function sendPollClosedNotification(int $creatorId, array $stats, string $reason): void {
    $message = "🔔 <b>Poll {$reason}</b>\n\n";
    $message .= "📊 <b>" . esc($stats['poll']['question']) . "</b>\n\n";
    $message .= "Total votes: {$stats['total_votes']}\n\n";
    $message .= "<b>Final Results:</b>\n";
    foreach ($stats['options'] as $option) {
        $percentage = $stats['total_votes'] > 0
            ? round(($option['vote_count'] / $stats['total_votes']) * 100, 1)
            : 0;
        $message .= "• " . esc($option['option_text']) . " – {$percentage}% ({$option['vote_count']} votes)\n";
    }
    sendMessage($creatorId, $message);
}

// ============================================================================
// COMMAND HANDLERS
// ============================================================================

function handleStart(SQLite3 $db, array $message): void {
    $chatId = $message['chat']['id'];
    $user = $message['from'];

    saveUser($db, $user);

    // Deep-link share: /start poll_<id> renders that poll into this chat.
    $parts = explode(' ', trim($message['text'] ?? ''), 2);
    if (isset($parts[1]) && str_starts_with($parts[1], 'poll_')) {
        $pollId = (int)substr($parts[1], 5);
        renderPollIntoChat($db, $pollId, $chatId);
        return;
    }

    clearUserState($db, $user['id']);

    $welcomeText = "👋 <b>Welcome to Poll Bot!</b>\n\n";
    $welcomeText .= "Create rich, customizable polls with advanced features:\n";
    $welcomeText .= "✅ Live vote tracking & statistics\n";
    $welcomeText .= "✅ Anonymous or public, single or multiple answers\n";
    $welcomeText .= "✅ Quiz mode with a correct answer\n";
    $welcomeText .= "✅ Expiration dates & max-votes alerts\n";
    $welcomeText .= "✅ Share into any chat (inline) & CSV export\n\n";
    $welcomeText .= "Click the button below to create your first poll!";

    $keyboard = [
        'inline_keyboard' => [
            [['text' => '➕ Create New Poll', 'callback_data' => CB_CREATE_POLL]],
            [['text' => '📊 My Polls', 'callback_data' => CB_MYPOLLS]],
        ],
    ];
    sendMessage($chatId, $welcomeText, $keyboard);
}

/** Render an existing poll into a chat and track the message ref. */
function renderPollIntoChat(SQLite3 $db, int $pollId, int $chatId): void {
    $content = renderPollContent($db, $pollId);
    if (!$content) {
        sendMessage($chatId, "❌ Poll not found.");
        return;
    }
    [$text, $keyboard] = $content;
    $resp = sendMessage($chatId, $text, $keyboard);
    if ($resp && ($resp['ok'] ?? false)) {
        addMessageRef($db, $pollId, $chatId, (int)$resp['result']['message_id'], null);
    }
}

function handleHelp(SQLite3 $db, array $message): void {
    $chatId = $message['chat']['id'];

    $helpText = "📖 <b>Poll Bot Help</b>\n\n";
    $helpText .= "<b>Commands:</b>\n";
    $helpText .= "/start - Start the bot and create a new poll\n";
    $helpText .= "/help - Show this help message\n";
    $helpText .= "/mypolls - View all your polls with statistics\n";
    $helpText .= "/done - Finish adding options (during poll creation)\n";
    $helpText .= "/cancel - Cancel the current operation\n";
    $helpText .= "/export &lt;id&gt; - Export a poll's results as CSV\n\n";
    $helpText .= "<b>Creating a Poll:</b>\n";
    $helpText .= "1. Click 'Create New Poll'\n";
    $helpText .= "2. Send your poll question\n";
    $helpText .= "3. Send options one by one\n";
    $helpText .= "4. Type /done when finished\n";
    $helpText .= "5. Configure settings (optional)\n";
    $helpText .= "6. Save and share!\n\n";
    $helpText .= "<b>Settings:</b>\n";
    $helpText .= "• Allow / disallow revoting\n";
    $helpText .= "• Anonymous or public voters\n";
    $helpText .= "• Single or multiple answers\n";
    $helpText .= "• Quiz mode (correct answer + explanation)\n";
    $helpText .= "• Expiration date & max-votes alert\n\n";
    $helpText .= "Use the 📤 Share button on a poll to post it in any chat.";

    sendMessage($chatId, $helpText);
}

function handleMyPolls(SQLite3 $db, int $chatId, int $userId, int $messageId = null): void {
    $polls = getUserPolls($db, $userId);

    if (empty($polls)) {
        $msg = "📊 You haven't created any polls yet.\n\nUse /start to create your first poll!";
        if ($messageId) { editMessage($chatId, $messageId, $msg); } else { sendMessage($chatId, $msg); }
        return;
    }

    $text = "📊 <b>Your Polls</b>\n\nClick on a poll to view detailed statistics:";
    $keyboard = ['inline_keyboard' => []];

    foreach ($polls as $poll) {
        $truncatedQuestion = truncate($poll['question'], 40);
        $statusEmoji = match ($poll['status']) {
            POLL_ACTIVE => '🟢',
            POLL_EXPIRED => '🔴',
            POLL_CLOSED => '⚫',
            default => '⚪',
        };
        $buttonText = $statusEmoji . ' ' . $truncatedQuestion . ' (' . $poll['total_votes'] . ')';
        $keyboard['inline_keyboard'][] = [
            ['text' => $buttonText, 'callback_data' => CB_VIEW . $poll['poll_id']],
        ];
    }

    if ($messageId) {
        editMessage($chatId, $messageId, $text, $keyboard);
    } else {
        sendMessage($chatId, $text, $keyboard);
    }
}

// ============================================================================
// POLL CREATION FLOW
// ============================================================================

function startPollCreation(SQLite3 $db, int $userId, int $chatId): void {
    clearUserState($db, $userId);
    setUserState($db, $userId, STATE_AWAITING_QUESTION);
    sendMessage($chatId, "📝 <b>Step 1: Poll Question</b>\n\nPlease send me your poll question (max " . MAX_QUESTION_LEN . " characters):");
}

function handlePollQuestion(SQLite3 $db, int $userId, int $chatId, string $question): void {
    if (mb_strlen($question) > MAX_QUESTION_LEN) {
        sendMessage($chatId, "❌ Question is too long (max " . MAX_QUESTION_LEN . " characters). Please send a shorter question.");
        return;
    }
    saveTempPoll($db, $userId, ['question' => $question, 'options' => []]);
    setUserState($db, $userId, STATE_AWAITING_OPTIONS);

    $text = "✅ Question saved!\n\n";
    $text .= "📋 <b>Step 2: Poll Options</b>\n\n";
    $text .= "Send me the poll options one by one.\n";
    $text .= "When you're done, type /done\n\n";
    $text .= "<i>Minimum " . MIN_OPTIONS . ", maximum " . MAX_OPTIONS . " options.</i>";
    sendMessage($chatId, $text);
}

function handlePollOption(SQLite3 $db, int $userId, int $chatId, string $option): void {
    $tempPoll = getTempPoll($db, $userId);
    if (!$tempPoll) {
        sendMessage($chatId, "❌ Error: No poll in progress. Use /start to begin.");
        return;
    }
    if (mb_strlen($option) > MAX_OPTION_LEN) {
        sendMessage($chatId, "❌ Option is too long (max " . MAX_OPTION_LEN . " characters). Please send a shorter option.");
        return;
    }
    $options = $tempPoll['options'];
    if (count($options) >= MAX_OPTIONS) {
        sendMessage($chatId, "❌ You already have the maximum of " . MAX_OPTIONS . " options. Type /done to continue.");
        return;
    }
    $options[] = $option;
    $tempPoll['options'] = $options;
    saveTempPoll($db, $userId, $tempPoll);

    $count = count($options);
    $text = "✅ Option {$count} added: <b>" . esc($option) . "</b>\n\n";
    $text .= ($count >= MAX_OPTIONS)
        ? "You've reached the maximum. Type /done to continue."
        : "Send another option or type /done to continue.";
    sendMessage($chatId, $text);
}

function finishOptions(SQLite3 $db, int $userId, int $chatId): void {
    $tempPoll = getTempPoll($db, $userId);
    if (!$tempPoll || count($tempPoll['options']) < MIN_OPTIONS) {
        sendMessage($chatId, "❌ You need at least " . MIN_OPTIONS . " options. Please add more options.");
        return;
    }
    setUserState($db, $userId, STATE_AWAITING_SETTINGS);
    showSettingsMenu($db, $userId, $chatId);
}

function showSettingsMenu(SQLite3 $db, int $userId, int $chatId, int $messageId = null): void {
    $tempPoll = getTempPoll($db, $userId);
    if (!$tempPoll) {
        return;
    }

    $text = "⚙️ <b>Step 3: Settings</b>\n\n";
    $text .= "<b>Question:</b> " . esc($tempPoll['question']) . "\n\n";
    $text .= "<b>Options:</b>\n";
    foreach ($tempPoll['options'] as $i => $opt) {
        $star = ($tempPoll['is_quiz'] && (int)$tempPoll['correct_option_index'] === $i) ? ' ✅' : '';
        $text .= ($i + 1) . ". " . esc($opt) . $star . "\n";
    }
    $text .= "\n<b>Current Settings:</b>\n";
    $text .= "• Allow revote: " . ($tempPoll['allow_revote'] ? '✅ Yes' : '❌ No') . "\n";
    $text .= "• Anonymous: " . ($tempPoll['is_anonymous'] ? '✅ Yes' : '👁 No (public)') . "\n";
    $text .= "• Multiple answers: " . ($tempPoll['allows_multiple'] ? '✅ Yes' : '❌ No') . "\n";
    $text .= "• Quiz mode: " . ($tempPoll['is_quiz'] ? '✅ Yes' : '❌ No') . "\n";
    $text .= "• Expiration: " . ($tempPoll['expiry_datetime'] ?? '❌ Not set') . "\n";
    $text .= "• Max votes alert: " . ($tempPoll['notify_on_max'] ? ('✅ ' . ($tempPoll['max_votes'] ?? '?') . ' votes') : '❌ No');
    $text .= "\n\nConfigure your settings or save the poll:";

    $kb = [
        [['text' => ($tempPoll['allow_revote'] ? '✅' : '☐') . ' Allow Revote', 'callback_data' => CB_TGL_REVOTE]],
        [['text' => ($tempPoll['is_anonymous'] ? '✅' : '☐') . ' Anonymous', 'callback_data' => CB_TGL_ANON]],
        [['text' => ($tempPoll['allows_multiple'] ? '✅' : '☐') . ' Multiple Answers', 'callback_data' => CB_TGL_MULTI]],
        [['text' => ($tempPoll['is_quiz'] ? '✅' : '☐') . ' Quiz Mode', 'callback_data' => CB_TGL_QUIZ]],
        [['text' => '📅 Set Expiration', 'callback_data' => CB_SET_EXPIRY]],
        [['text' => ($tempPoll['notify_on_max'] ? '✅' : '☐') . ' Notify on Max Votes', 'callback_data' => CB_TGL_NOTIFY]],
        [['text' => '💾 Save & Generate Poll', 'callback_data' => CB_SAVE]],
        [['text' => '❌ Cancel', 'callback_data' => CB_CANCEL]],
    ];

    // Quiz mode: show "set correct answer" buttons.
    if ($tempPoll['is_quiz']) {
        $correctRow = [];
        foreach ($tempPoll['options'] as $i => $opt) {
            $mark = ((int)$tempPoll['correct_option_index'] === $i) ? '✅' : (string)($i + 1);
            $correctRow[] = ['text' => $mark, 'callback_data' => CB_QUIZ_CORRECT . $i];
        }
        array_splice($kb, 4, 0, [$correctRow]);
        $text .= "\n\n<i>Quiz mode: tap a number above to mark the correct answer.</i>";
    }

    $keyboard = ['inline_keyboard' => $kb];

    if ($messageId) {
        editMessage($chatId, $messageId, $text, $keyboard);
    } else {
        sendMessage($chatId, $text, $keyboard);
    }
}

/** Generic boolean toggle on the draft. */
function toggleTempFlag(SQLite3 $db, int $userId, string $field): void {
    $tempPoll = getTempPoll($db, $userId);
    if (!$tempPoll) return;
    $tempPoll[$field] = $tempPoll[$field] ? 0 : 1;
    saveTempPoll($db, $userId, $tempPoll);
}

function requestExpiration(SQLite3 $db, int $userId, int $chatId): void {
    setUserState($db, $userId, STATE_AWAITING_EXPIRY);
    $text = "📅 <b>Set Expiration Date &amp; Time</b>\n\n";
    $text .= "Send the expiration date and time in this format:\n";
    $text .= "<code>YYYY-MM-DD HH:MM</code>\n\n";
    $text .= "Example: <code>2025-12-31 23:59</code>\n\n";
    $text .= "Or send /skip to skip this setting.";
    sendMessage($chatId, $text);
}

function handleExpirationInput(SQLite3 $db, int $userId, int $chatId, string $input): void {
    if ($input === '/skip') {
        setUserState($db, $userId, STATE_AWAITING_SETTINGS);
        showSettingsMenu($db, $userId, $chatId);
        return;
    }
    $datetime = DateTime::createFromFormat('Y-m-d H:i', $input);
    if (!$datetime || $datetime->format('Y-m-d H:i') !== $input) {
        sendMessage($chatId, "❌ Invalid format. Please use: YYYY-MM-DD HH:MM\n\nExample: 2025-12-31 23:59");
        return;
    }
    if ($datetime <= new DateTime()) {
        sendMessage($chatId, "❌ Expiration date must be in the future.");
        return;
    }
    $tempPoll = getTempPoll($db, $userId);
    $tempPoll['expiry_datetime'] = $datetime->format('Y-m-d H:i:s');
    saveTempPoll($db, $userId, $tempPoll);

    setUserState($db, $userId, STATE_AWAITING_SETTINGS);
    sendMessage($chatId, "✅ Expiration set to: " . $datetime->format('Y-m-d H:i'));
    showSettingsMenu($db, $userId, $chatId);
}

function requestMaxVotes(SQLite3 $db, int $userId, int $chatId): void {
    setUserState($db, $userId, STATE_AWAITING_MAX_VOTES);
    $text = "🔢 <b>Set Maximum Votes</b>\n\n";
    $text .= "Send the maximum number of votes before notification.\n\n";
    $text .= "Example: <code>100</code>\n\n";
    $text .= "Or send /skip to cancel this setting.";
    sendMessage($chatId, $text);
}

function handleMaxVotesInput(SQLite3 $db, int $userId, int $chatId, string $input): void {
    if ($input === '/skip') {
        // Clearing max votes also disables the notification to avoid a desync.
        $tempPoll = getTempPoll($db, $userId);
        $tempPoll['max_votes'] = null;
        $tempPoll['notify_on_max'] = 0;
        saveTempPoll($db, $userId, $tempPoll);
        setUserState($db, $userId, STATE_AWAITING_SETTINGS);
        showSettingsMenu($db, $userId, $chatId);
        return;
    }
    if (!ctype_digit($input) || (int)$input <= 0) {
        sendMessage($chatId, "❌ Please send a valid positive whole number.");
        return;
    }
    $tempPoll = getTempPoll($db, $userId);
    $tempPoll['max_votes'] = (int)$input;
    $tempPoll['notify_on_max'] = 1;
    saveTempPoll($db, $userId, $tempPoll);

    setUserState($db, $userId, STATE_AWAITING_SETTINGS);
    sendMessage($chatId, "✅ Max votes set to: " . (int)$input);
    showSettingsMenu($db, $userId, $chatId);
}

function requestQuizExplanation(SQLite3 $db, int $userId, int $chatId): void {
    setUserState($db, $userId, STATE_AWAITING_QUIZ_EXPLANATION);
    sendMessage($chatId, "💡 <b>Quiz Explanation (optional)</b>\n\nSend an explanation shown after answering, or /skip.");
}

function handleQuizExplanationInput(SQLite3 $db, int $userId, int $chatId, string $input): void {
    $tempPoll = getTempPoll($db, $userId);
    if ($input !== '/skip') {
        $tempPoll['quiz_explanation'] = $input;
        saveTempPoll($db, $userId, $tempPoll);
    }
    setUserState($db, $userId, STATE_AWAITING_SETTINGS);
    showSettingsMenu($db, $userId, $chatId);
}

function savePollAndGenerate(SQLite3 $db, int $userId, int $chatId): void {
    $tempPoll = getTempPoll($db, $userId);
    if (!$tempPoll) {
        sendMessage($chatId, "❌ Error: No poll data found.");
        return;
    }
    // Validation
    if (count($tempPoll['options']) < MIN_OPTIONS) {
        sendMessage($chatId, "❌ Need at least " . MIN_OPTIONS . " options.");
        return;
    }
    if ($tempPoll['is_quiz'] && $tempPoll['correct_option_index'] === null) {
        sendMessage($chatId, "❌ Quiz mode requires a correct answer. Tap a number in the settings to choose it.");
        return;
    }

    $pollId = finalizePoll($db, $userId);
    if (!$pollId) {
        sendMessage($chatId, "❌ Error saving poll to database.");
        return;
    }

    // Render the poll into the creator's chat.
    renderPollIntoChat($db, $pollId, $chatId);

    $successText = "✅ <b>Poll #{$pollId} created!</b>\n\n";
    $successText .= "Tap 📤 Share on the poll above to post it in any chat, or pick from below.";
    $keyboard = [
        'inline_keyboard' => [
            [['text' => '📤 Share to a chat', 'switch_inline_query' => (string)$pollId]],
            [['text' => '📊 View My Polls', 'callback_data' => CB_MYPOLLS]],
            [['text' => '➕ Create Another Poll', 'callback_data' => CB_CREATE_POLL]],
        ],
    ];
    sendMessage($chatId, $successText, $keyboard);
}

// ============================================================================
// POLL DETAILS & MANAGEMENT
// ============================================================================

function showPollDetails(SQLite3 $db, int $pollId, int $chatId, int $userId, int $messageId): void {
    $stats = getPollStats($db, $pollId);
    if (!$stats) {
        editMessage($chatId, $messageId, "❌ Poll not found.");
        return;
    }
    $poll = $stats['poll'];
    if ((int)$poll['creator_id'] !== $userId) {
        editMessage($chatId, $messageId, "❌ You can only manage your own polls.");
        return;
    }

    $statusLabel = match ($poll['status']) {
        POLL_ACTIVE => '🟢 Active',
        POLL_EXPIRED => '🔴 Expired',
        POLL_CLOSED => '⚫ Closed',
        default => '⚪ Unknown',
    };

    $text = "📊 <b>Poll #{$pollId} Statistics</b>\n\n";
    $text .= "<b>Question:</b> " . esc($poll['question']) . "\n";
    $text .= "<b>Status:</b> {$statusLabel}\n";
    $text .= "<b>Total Votes:</b> {$stats['total_votes']}\n";
    if ($poll['expiry_datetime']) {
        $text .= "<b>Expires:</b> " . (new DateTime($poll['expiry_datetime']))->format('Y-m-d H:i') . "\n";
    }
    $text .= "\n<b>Results:</b>\n";
    foreach ($stats['options'] as $option) {
        $percentage = $stats['total_votes'] > 0
            ? round(($option['vote_count'] / $stats['total_votes']) * 100, 1)
            : 0;
        $barLength = (int)($percentage / 5);
        $bar = str_repeat('█', $barLength) . str_repeat('░', 20 - $barLength);
        $text .= "\n" . esc($option['option_text']) . "\n";
        $text .= "{$bar} {$percentage}%  ({$option['vote_count']})\n";
    }

    $rows = [];
    if ($poll['status'] === POLL_ACTIVE) {
        $rows[] = [['text' => '🔒 Close', 'callback_data' => CB_CLOSE . $pollId]];
    } else {
        $rows[] = [['text' => '🔓 Reopen', 'callback_data' => CB_REOPEN . $pollId]];
    }
    $rows[] = [
        ['text' => '✏️ Edit', 'callback_data' => CB_EDIT . $pollId],
        ['text' => '📤 Share', 'switch_inline_query' => (string)$pollId],
    ];
    $rows[] = [['text' => '📄 Export CSV', 'callback_data' => CB_EXPORT . $pollId]];
    if (!$poll['is_anonymous']) {
        $rows[] = [['text' => '👁 Who voted', 'callback_data' => CB_VOTERS . $pollId]];
    }
    $rows[] = [['text' => '🗑 Delete', 'callback_data' => CB_DELETE . $pollId]];
    $rows[] = [['text' => '« Back to My Polls', 'callback_data' => CB_MYPOLLS]];

    editMessage($chatId, $messageId, $text, ['inline_keyboard' => $rows]);
}

function setPollStatus(SQLite3 $db, int $pollId, int $userId, string $status): bool {
    $poll = getPoll($db, $pollId);
    if (!$poll || (int)$poll['creator_id'] !== $userId) {
        return false;
    }
    $closedAt = $status === POLL_ACTIVE ? null : date('Y-m-d H:i:s');
    $stmt = $db->prepare("UPDATE polls SET status = :s, closed_at = :c WHERE poll_id = :p");
    $stmt->bindValue(':s', $status, SQLITE3_TEXT);
    $stmt->bindValue(':c', $closedAt, $closedAt === null ? SQLITE3_NULL : SQLITE3_TEXT);
    $stmt->bindValue(':p', $pollId, SQLITE3_INTEGER);
    $stmt->execute();
    updatePollMessages($db, $pollId);
    return true;
}

function confirmDeletePoll(SQLite3 $db, int $pollId, int $userId, int $chatId, int $messageId): void {
    $poll = getPoll($db, $pollId);
    if (!$poll || (int)$poll['creator_id'] !== $userId) {
        editMessage($chatId, $messageId, "❌ Not found.");
        return;
    }
    $text = "🗑 <b>Delete poll #{$pollId}?</b>\n\n" . esc(truncate($poll['question'], 80)) . "\n\nThis permanently removes the poll and all its votes.";
    $kb = ['inline_keyboard' => [[
        ['text' => '✅ Yes, delete', 'callback_data' => CB_DELCONFIRM . $pollId],
        ['text' => '« Cancel', 'callback_data' => CB_VIEW . $pollId],
    ]]];
    editMessage($chatId, $messageId, $text, $kb);
}

function deletePoll(SQLite3 $db, int $pollId, int $userId, int $chatId, int $messageId): void {
    $poll = getPoll($db, $pollId);
    if (!$poll || (int)$poll['creator_id'] !== $userId) {
        editMessage($chatId, $messageId, "❌ Not found.");
        return;
    }
    $stmt = $db->prepare("DELETE FROM polls WHERE poll_id = :p");
    $stmt->bindValue(':p', $pollId, SQLITE3_INTEGER);
    $stmt->execute();
    editMessage($chatId, $messageId, "🗑 Poll #{$pollId} deleted.", ['inline_keyboard' => [[
        ['text' => '« Back to My Polls', 'callback_data' => CB_MYPOLLS],
    ]]]);
}

function showEditMenu(SQLite3 $db, int $pollId, int $userId, int $chatId, int $messageId): void {
    $poll = getPoll($db, $pollId);
    if (!$poll || (int)$poll['creator_id'] !== $userId) {
        editMessage($chatId, $messageId, "❌ Not found.");
        return;
    }
    $text = "✏️ <b>Edit poll #{$pollId}</b>\n\nWhat do you want to change?\n\n<i>Note: changing options resets existing votes.</i>";
    $kb = ['inline_keyboard' => [
        [['text' => '📝 Edit question', 'callback_data' => CB_EDITQ . $pollId]],
        [['text' => '📋 Replace options', 'callback_data' => CB_EDITO . $pollId]],
        [['text' => '« Back', 'callback_data' => CB_VIEW . $pollId]],
    ]];
    editMessage($chatId, $messageId, $text, $kb);
}

function startEditQuestion(SQLite3 $db, int $pollId, int $userId, int $chatId): void {
    setUserState($db, $userId, STATE_AWAITING_EDIT_QUESTION, ['poll_id' => $pollId]);
    sendMessage($chatId, "📝 Send the new question (max " . MAX_QUESTION_LEN . " chars):");
}

function handleEditQuestionInput(SQLite3 $db, int $userId, int $chatId, string $input, array $ctx): void {
    if (mb_strlen($input) > MAX_QUESTION_LEN) {
        sendMessage($chatId, "❌ Too long (max " . MAX_QUESTION_LEN . "). Try again.");
        return;
    }
    $pollId = (int)($ctx['poll_id'] ?? 0);
    $poll = getPoll($db, $pollId);
    if (!$poll || (int)$poll['creator_id'] !== $userId) {
        clearUserState($db, $userId);
        sendMessage($chatId, "❌ Poll not found.");
        return;
    }
    $stmt = $db->prepare("UPDATE polls SET question = :q WHERE poll_id = :p");
    $stmt->bindValue(':q', $input, SQLITE3_TEXT);
    $stmt->bindValue(':p', $pollId, SQLITE3_INTEGER);
    $stmt->execute();
    clearUserState($db, $userId);
    updatePollMessages($db, $pollId);
    sendMessage($chatId, "✅ Question updated for poll #{$pollId}.");
}

function startEditOptions(SQLite3 $db, int $pollId, int $userId, int $chatId): void {
    setUserState($db, $userId, STATE_AWAITING_EDIT_OPTIONS, ['poll_id' => $pollId, 'options' => []]);
    sendMessage($chatId, "📋 Send the new options one by one (this replaces all current options and resets votes). Type /done when finished.\n\n<i>Min " . MIN_OPTIONS . ", max " . MAX_OPTIONS . ".</i>");
}

function handleEditOptionInput(SQLite3 $db, int $userId, int $chatId, string $input, array $ctx): void {
    $options = $ctx['options'] ?? [];
    if (mb_strlen($input) > MAX_OPTION_LEN) {
        sendMessage($chatId, "❌ Option too long (max " . MAX_OPTION_LEN . ").");
        return;
    }
    if (count($options) >= MAX_OPTIONS) {
        sendMessage($chatId, "❌ Max " . MAX_OPTIONS . " options. Type /done.");
        return;
    }
    $options[] = $input;
    $ctx['options'] = $options;
    setUserState($db, $userId, STATE_AWAITING_EDIT_OPTIONS, $ctx);
    $count = count($options);
    sendMessage($chatId, "✅ Option {$count} added. Send another or /done.");
}

function finishEditOptions(SQLite3 $db, int $userId, int $chatId, array $ctx): void {
    $options = $ctx['options'] ?? [];
    if (count($options) < MIN_OPTIONS) {
        sendMessage($chatId, "❌ Need at least " . MIN_OPTIONS . " options.");
        return;
    }
    $pollId = (int)($ctx['poll_id'] ?? 0);
    $poll = getPoll($db, $pollId);
    if (!$poll || (int)$poll['creator_id'] !== $userId) {
        clearUserState($db, $userId);
        sendMessage($chatId, "❌ Poll not found.");
        return;
    }

    $db->exec('BEGIN');
    try {
        // Deleting options cascades to their votes.
        $stmt = $db->prepare("DELETE FROM poll_options WHERE poll_id = :p");
        $stmt->bindValue(':p', $pollId, SQLITE3_INTEGER);
        $stmt->execute();
        foreach ($options as $i => $opt) {
            $stmt = $db->prepare("INSERT INTO poll_options (poll_id, option_text, option_index) VALUES (:p, :t, :i)");
            $stmt->bindValue(':p', $pollId, SQLITE3_INTEGER);
            $stmt->bindValue(':t', $opt, SQLITE3_TEXT);
            $stmt->bindValue(':i', $i, SQLITE3_INTEGER);
            $stmt->execute();
        }
        // Reset quiz correct index if now out of range and clear max-notified flag.
        $stmt = $db->prepare("UPDATE polls SET max_notified = 0, correct_option_index = CASE WHEN correct_option_index >= :cnt THEN NULL ELSE correct_option_index END WHERE poll_id = :p");
        $stmt->bindValue(':cnt', count($options), SQLITE3_INTEGER);
        $stmt->bindValue(':p', $pollId, SQLITE3_INTEGER);
        $stmt->execute();
        $db->exec('COMMIT');
    } catch (Throwable $e) {
        $db->exec('ROLLBACK');
        sendMessage($chatId, "❌ Failed to update options.");
        return;
    }

    clearUserState($db, $userId);
    updatePollMessages($db, $pollId);
    sendMessage($chatId, "✅ Options replaced for poll #{$pollId} (votes were reset).");
}

// ============================================================================
// EXPORT & VOTERS
// ============================================================================

function exportPollCsv(SQLite3 $db, int $pollId, int $userId, int $chatId): void {
    $stats = getPollStats($db, $pollId);
    if (!$stats || (int)$stats['poll']['creator_id'] !== $userId) {
        sendMessage($chatId, "❌ Poll not found.");
        return;
    }
    $poll = $stats['poll'];
    $total = $stats['total_votes'];

    $tmp = tempnam(sys_get_temp_dir(), 'poll');
    $fh = fopen($tmp, 'w');
    fputcsv($fh, ['Poll ID', $pollId]);
    fputcsv($fh, ['Question', $poll['question']]);
    fputcsv($fh, ['Status', $poll['status']]);
    fputcsv($fh, ['Total votes', $total]);
    fputcsv($fh, []);
    fputcsv($fh, ['Option', 'Votes', 'Percent']);
    foreach ($stats['options'] as $opt) {
        $pct = $total > 0 ? round(($opt['vote_count'] / $total) * 100, 1) : 0;
        fputcsv($fh, [$opt['option_text'], $opt['vote_count'], $pct . '%']);
    }

    // Voter detail for non-anonymous polls.
    if (!$poll['is_anonymous']) {
        fputcsv($fh, []);
        fputcsv($fh, ['Voter', 'Username', 'Option', 'Voted at']);
        $stmt = $db->prepare("
            SELECT u.first_name, u.last_name, u.username, po.option_text, v.voted_at
            FROM votes v
            JOIN poll_options po ON po.option_id = v.option_id
            LEFT JOIN users u ON u.user_id = v.user_id
            WHERE v.poll_id = :p
            ORDER BY v.voted_at
        ");
        $stmt->bindValue(':p', $pollId, SQLITE3_INTEGER);
        $res = $stmt->execute();
        while ($row = $res->fetchArray(SQLITE3_ASSOC)) {
            $name = trim(($row['first_name'] ?? '') . ' ' . ($row['last_name'] ?? ''));
            fputcsv($fh, [$name, $row['username'] ?? '', $row['option_text'], $row['voted_at']]);
        }
    }
    fclose($fh);

    sendDocument($chatId, $tmp, "poll_{$pollId}.csv", "📄 Results for poll #{$pollId}");
    @unlink($tmp);
}

function showVoters(SQLite3 $db, int $pollId, int $userId, int $chatId, int $messageId): void {
    $poll = getPoll($db, $pollId);
    if (!$poll || (int)$poll['creator_id'] !== $userId) {
        editMessage($chatId, $messageId, "❌ Not found.");
        return;
    }
    if ($poll['is_anonymous']) {
        editMessage($chatId, $messageId, "👁 This poll is anonymous; voter identities aren't tracked.");
        return;
    }
    $stmt = $db->prepare("
        SELECT u.first_name, u.username, po.option_text
        FROM votes v
        JOIN poll_options po ON po.option_id = v.option_id
        LEFT JOIN users u ON u.user_id = v.user_id
        WHERE v.poll_id = :p
        ORDER BY po.option_index, v.voted_at
        LIMIT 100
    ");
    $stmt->bindValue(':p', $pollId, SQLITE3_INTEGER);
    $res = $stmt->execute();

    $text = "👁 <b>Voters for poll #{$pollId}</b>\n\n";
    $any = false;
    while ($row = $res->fetchArray(SQLITE3_ASSOC)) {
        $any = true;
        $who = $row['username'] ? '@' . $row['username'] : ($row['first_name'] ?? 'Unknown');
        $text .= "• " . esc($who) . " → " . esc($row['option_text']) . "\n";
    }
    if (!$any) {
        $text .= "<i>No votes yet.</i>";
    }
    $kb = ['inline_keyboard' => [[['text' => '« Back', 'callback_data' => CB_VIEW . $pollId]]]];
    editMessage($chatId, $messageId, $text, $kb);
}

// ============================================================================
// CALLBACK QUERY HANDLER
// ============================================================================

function handleCallbackQuery(SQLite3 $db, array $callbackQuery): void {
    $callbackId = $callbackQuery['id'];
    $data = $callbackQuery['data'] ?? '';
    $userId = $callbackQuery['from']['id'];
    saveUser($db, $callbackQuery['from']);

    // Voting can come from an inline message (no 'message'); handle separately.
    if (str_starts_with($data, CB_VOTE)) {
        handleVoteCallback($db, $callbackQuery);
        return;
    }

    if (!isset($callbackQuery['message'])) {
        answerCallback($callbackId);
        return;
    }
    $chatId = $callbackQuery['message']['chat']['id'];
    $messageId = $callbackQuery['message']['message_id'];

    answerCallback($callbackId);

    match (true) {
        $data === CB_CREATE_POLL => startPollCreation($db, $userId, $chatId),
        $data === CB_CANCEL => (function () use ($db, $userId, $chatId) {
            clearUserState($db, $userId);
            sendMessage($chatId, "❌ Poll creation cancelled.");
        })(),
        $data === CB_MYPOLLS => handleMyPolls($db, $chatId, $userId, $messageId),
        $data === CB_TGL_REVOTE => (function () use ($db, $userId, $chatId, $messageId) {
            toggleTempFlag($db, $userId, 'allow_revote');
            showSettingsMenu($db, $userId, $chatId, $messageId);
        })(),
        $data === CB_TGL_ANON => (function () use ($db, $userId, $chatId, $messageId) {
            toggleTempFlag($db, $userId, 'is_anonymous');
            showSettingsMenu($db, $userId, $chatId, $messageId);
        })(),
        $data === CB_TGL_MULTI => (function () use ($db, $userId, $chatId, $messageId) {
            toggleTempFlag($db, $userId, 'allows_multiple');
            showSettingsMenu($db, $userId, $chatId, $messageId);
        })(),
        $data === CB_TGL_QUIZ => (function () use ($db, $userId, $chatId, $messageId) {
            $tp = getTempPoll($db, $userId);
            if (!$tp) { return; }
            $turningOn = !$tp['is_quiz'];
            toggleTempFlag($db, $userId, 'is_quiz');
            if ($turningOn) {
                // Quiz is single-answer; disable multiple.
                $tp = getTempPoll($db, $userId);
                $tp['allows_multiple'] = 0;
                saveTempPoll($db, $userId, $tp);
            }
            showSettingsMenu($db, $userId, $chatId, $messageId);
        })(),
        $data === CB_TGL_NOTIFY => (function () use ($db, $userId, $chatId, $messageId) {
            $tp = getTempPoll($db, $userId);
            if (!$tp) { return; }
            if ($tp['notify_on_max']) {
                $tp['notify_on_max'] = 0;
                $tp['max_votes'] = null;
                saveTempPoll($db, $userId, $tp);
                showSettingsMenu($db, $userId, $chatId, $messageId);
            } else {
                requestMaxVotes($db, $userId, $chatId);
            }
        })(),
        str_starts_with($data, CB_QUIZ_CORRECT) => (function () use ($db, $userId, $chatId, $messageId, $data) {
            $idx = (int)substr($data, strlen(CB_QUIZ_CORRECT));
            $tp = getTempPoll($db, $userId);
            if ($tp && $idx < count($tp['options'])) {
                $tp['correct_option_index'] = $idx;
                saveTempPoll($db, $userId, $tp);
                if (empty($tp['quiz_explanation'])) {
                    requestQuizExplanation($db, $userId, $chatId);
                    return;
                }
            }
            showSettingsMenu($db, $userId, $chatId, $messageId);
        })(),
        $data === CB_SET_EXPIRY => requestExpiration($db, $userId, $chatId),
        $data === CB_SAVE => savePollAndGenerate($db, $userId, $chatId),
        str_starts_with($data, CB_DELCONFIRM) => deletePoll($db, (int)substr($data, strlen(CB_DELCONFIRM)), $userId, $chatId, $messageId),
        str_starts_with($data, CB_DELETE) => confirmDeletePoll($db, (int)substr($data, strlen(CB_DELETE)), $userId, $chatId, $messageId),
        str_starts_with($data, CB_CLOSE) => (function () use ($db, $data, $userId, $chatId, $messageId) {
            $pid = (int)substr($data, strlen(CB_CLOSE));
            setPollStatus($db, $pid, $userId, POLL_CLOSED);
            showPollDetails($db, $pid, $chatId, $userId, $messageId);
        })(),
        str_starts_with($data, CB_REOPEN) => (function () use ($db, $data, $userId, $chatId, $messageId) {
            $pid = (int)substr($data, strlen(CB_REOPEN));
            setPollStatus($db, $pid, $userId, POLL_ACTIVE);
            showPollDetails($db, $pid, $chatId, $userId, $messageId);
        })(),
        str_starts_with($data, CB_EDITQ) => startEditQuestion($db, (int)substr($data, strlen(CB_EDITQ)), $userId, $chatId),
        str_starts_with($data, CB_EDITO) => startEditOptions($db, (int)substr($data, strlen(CB_EDITO)), $userId, $chatId),
        str_starts_with($data, CB_EDIT) => showEditMenu($db, (int)substr($data, strlen(CB_EDIT)), $userId, $chatId, $messageId),
        str_starts_with($data, CB_EXPORT) => exportPollCsv($db, (int)substr($data, strlen(CB_EXPORT)), $userId, $chatId),
        str_starts_with($data, CB_VOTERS) => showVoters($db, (int)substr($data, strlen(CB_VOTERS)), $userId, $chatId, $messageId),
        str_starts_with($data, CB_RESULTS) => updatePollMessages($db, (int)substr($data, strlen(CB_RESULTS))),
        str_starts_with($data, CB_VIEW) => showPollDetails($db, (int)substr($data, strlen(CB_VIEW)), $chatId, $userId, $messageId),
        default => null,
    };
}

/** Handle a vote button tap (works for chat and inline messages). */
function handleVoteCallback(SQLite3 $db, array $callbackQuery): void {
    $callbackId = $callbackQuery['id'];
    $data = $callbackQuery['data'];
    $userId = $callbackQuery['from']['id'];

    // data: vote_<pollId>_<optionIndex>
    $rest = substr($data, strlen(CB_VOTE));
    $parts = explode('_', $rest);
    if (count($parts) < 2) {
        answerCallback($callbackId, 'Invalid vote.', true);
        return;
    }
    $pollId = (int)$parts[0];
    $optionIndex = (int)$parts[1];

    $poll = getPoll($db, $pollId);
    if (!$poll) {
        answerCallback($callbackId, 'Poll not found.', true);
        return;
    }
    if ($poll['status'] !== POLL_ACTIVE) {
        answerCallback($callbackId, 'This poll is closed.', true);
        return;
    }

    $status = recordVote($db, $poll, $userId, $optionIndex);

    $feedback = match ($status) {
        'added' => '✅ Vote recorded!',
        'removed' => '↩️ Vote removed.',
        'changed' => '🔁 Vote changed.',
        'rejected' => '⚠️ You already voted (revoting is off).',
        'closed' => 'This poll is closed.',
        default => 'Something went wrong.',
    };

    // Quiz feedback overrides the generic message on a fresh vote.
    if ($poll['is_quiz'] && in_array($status, ['added', 'changed'], true)) {
        $correct = (int)$poll['correct_option_index'] === $optionIndex;
        $feedback = $correct ? '✅ Correct!' : '❌ Wrong answer.';
        if (!empty($poll['quiz_explanation'])) {
            $feedback .= "\n💡 " . $poll['quiz_explanation'];
        }
    }

    answerCallback($callbackId, $feedback, $poll['is_quiz'] || $status === 'rejected');

    if (in_array($status, ['added', 'removed', 'changed'], true)) {
        updatePollMessages($db, $pollId);
        checkMaxVotesNotification($db, $pollId);
    }
}

// ============================================================================
// INLINE QUERY HANDLER (sharing)
// ============================================================================

function handleInlineQuery(SQLite3 $db, array $inlineQuery): void {
    $queryId = $inlineQuery['id'];
    $userId = $inlineQuery['from']['id'];
    $query = trim($inlineQuery['query'] ?? '');

    // List the user's active polls (optionally filtered by id or text).
    $sql = "SELECT poll_id, question FROM polls WHERE creator_id = :u AND status = :s";
    if ($query !== '') {
        $sql .= " AND (CAST(poll_id AS TEXT) = :q OR question LIKE :like)";
    }
    $sql .= " ORDER BY created_at DESC LIMIT 20";

    $stmt = $db->prepare($sql);
    $stmt->bindValue(':u', $userId, SQLITE3_INTEGER);
    $stmt->bindValue(':s', POLL_ACTIVE, SQLITE3_TEXT);
    if ($query !== '') {
        $stmt->bindValue(':q', $query, SQLITE3_TEXT);
        $stmt->bindValue(':like', '%' . $query . '%', SQLITE3_TEXT);
    }
    $res = $stmt->execute();

    $results = [];
    while ($row = $res->fetchArray(SQLITE3_ASSOC)) {
        $pollId = (int)$row['poll_id'];
        $content = renderPollContent($db, $pollId);
        if (!$content) {
            continue;
        }
        [$text, $keyboard] = $content;
        $results[] = [
            'type' => 'article',
            'id' => (string)$pollId,
            'title' => truncate($row['question'], 60),
            'description' => 'Tap to share this poll',
            'input_message_content' => [
                'message_text' => $text,
                'parse_mode' => 'HTML',
                'disable_web_page_preview' => true,
            ],
            'reply_markup' => $keyboard,
        ];
    }

    if (empty($results)) {
        $results[] = [
            'type' => 'article',
            'id' => 'none',
            'title' => 'No active polls',
            'description' => 'Create one with /start first',
            'input_message_content' => [
                'message_text' => 'No active polls to share yet — open the bot and use /start to create one.',
            ],
        ];
    }

    answerInlineQuery($queryId, $results);
}

/** Persist the inline_message_id so shared copies refresh on votes. */
function handleChosenInlineResult(SQLite3 $db, array $chosen): void {
    $pollId = (int)($chosen['result_id'] ?? 0);
    $inlineMessageId = $chosen['inline_message_id'] ?? null;
    if ($pollId > 0 && $inlineMessageId) {
        addMessageRef($db, $pollId, null, null, $inlineMessageId);
    }
}

// ============================================================================
// MESSAGE HANDLER
// ============================================================================

function handleMessage(SQLite3 $db, array $message): void {
    if (!isset($message['text'])) {
        return;
    }
    $chatId = $message['chat']['id'];
    $userId = $message['from']['id'];
    $text = trim($message['text']);

    saveUser($db, $message['from']);

    // Commands
    if (str_starts_with($text, '/')) {
        $cmd = strtolower(explode(' ', $text)[0]);
        // strip @botname suffix in groups
        $cmd = explode('@', $cmd)[0];
        switch ($cmd) {
            case '/start':
                handleStart($db, $message);
                return;
            case '/help':
                handleHelp($db, $message);
                return;
            case '/mypolls':
                handleMyPolls($db, $chatId, $userId);
                return;
            case '/cancel':
                clearUserState($db, $userId);
                sendMessage($chatId, "❌ Cancelled.");
                return;
            case '/export':
                $arg = trim(substr($text, strlen('/export')));
                if (ctype_digit($arg)) {
                    exportPollCsv($db, (int)$arg, $userId, $chatId);
                } else {
                    sendMessage($chatId, "Usage: /export &lt;poll id&gt;  (see /mypolls)");
                }
                return;
            case '/done':
                handleDone($db, $userId, $chatId);
                return;
            default:
                // /skip is consumed by state handlers below; otherwise unknown.
                if ($cmd !== '/skip') {
                    sendMessage($chatId, "❌ Unknown command. Use /help to see available commands.");
                    return;
                }
        }
    }

    // Conversation flow based on state
    $state = getUserState($db, $userId);
    if (!$state) {
        sendMessage($chatId, "👋 Welcome! Use /start to begin creating a poll.");
        return;
    }

    match ($state['state']) {
        STATE_AWAITING_QUESTION => handlePollQuestion($db, $userId, $chatId, $text),
        STATE_AWAITING_OPTIONS => handlePollOption($db, $userId, $chatId, $text),
        STATE_AWAITING_EXPIRY => handleExpirationInput($db, $userId, $chatId, $text),
        STATE_AWAITING_MAX_VOTES => handleMaxVotesInput($db, $userId, $chatId, $text),
        STATE_AWAITING_QUIZ_EXPLANATION => handleQuizExplanationInput($db, $userId, $chatId, $text),
        STATE_AWAITING_EDIT_QUESTION => handleEditQuestionInput($db, $userId, $chatId, $text, $state['data']),
        STATE_AWAITING_EDIT_OPTIONS => handleEditOptionInput($db, $userId, $chatId, $text, $state['data']),
        default => sendMessage($chatId, "❌ Unexpected state. Use /start to begin."),
    };
}

/** /done dispatches to creation or edit-options depending on state. */
function handleDone(SQLite3 $db, int $userId, int $chatId): void {
    $state = getUserState($db, $userId);
    if ($state && $state['state'] === STATE_AWAITING_EDIT_OPTIONS) {
        finishEditOptions($db, $userId, $chatId, $state['data']);
        return;
    }
    finishOptions($db, $userId, $chatId);
}

// ============================================================================
// MAIN LOOP
// ============================================================================

function runBot(): void {
    echo "🤖 Poll Bot started...\n";
    echo "Timezone: " . TIMEZONE . "\n";
    echo "Database: " . DB_FILE . "\n\n";

    $db = initDatabase();
    echo "✅ Database initialized\n";

    $offset = 0;

    while (true) {
        try {
            checkExpiredPolls($db);

            $response = apiRequest('getUpdates', [
                'offset' => $offset,
                'timeout' => 30,
                'allowed_updates' => ['message', 'callback_query', 'inline_query', 'chosen_inline_result'],
            ]);

            if (!$response || !($response['ok'] ?? false)) {
                echo "❌ Failed to get updates\n";
                sleep(5);
                continue;
            }

            foreach ($response['result'] as $update) {
                $offset = $update['update_id'] + 1;

                if (isset($update['message'])) {
                    handleMessage($db, $update['message']);
                } elseif (isset($update['callback_query'])) {
                    handleCallbackQuery($db, $update['callback_query']);
                } elseif (isset($update['inline_query'])) {
                    handleInlineQuery($db, $update['inline_query']);
                } elseif (isset($update['chosen_inline_result'])) {
                    handleChosenInlineResult($db, $update['chosen_inline_result']);
                }
            }
        } catch (Throwable $e) {
            echo "❌ Error: " . $e->getMessage() . "\n";
            error_log('Loop error: ' . $e->getMessage());
            sleep(5);
        }
    }
}

// ============================================================================
// START THE BOT
// ============================================================================

if (BOT_TOKEN === 'YOUR_BOT_TOKEN_HERE') {
    die("❌ Please set your bot token via the BOT_TOKEN environment variable (or edit the fallback constant).\n");
}

runBot();
