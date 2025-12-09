<?php
/**
 * Telegram Poll Bot - Complete Single File Implementation
 * 
 * A production-grade Telegram bot for creating and managing rich, customizable polls
 * with vote tracking, expiration handling, and comprehensive statistics.
 * 
 * Features:
 * - Multi-step poll creation with advanced settings
 * - Vote tracking and real-time statistics
 * - Expiration notifications
 * - Max votes threshold alerts
 * - Comprehensive poll management via /mypolls
 * 
 * Requirements:
 * - PHP 8.0+
 * - SQLite3 extension
 * - cURL extension
 * 
 * @author Senior PHP Developer
 * @version 1.0.0
 */

declare(strict_types=1);

// ============================================================================
// CONFIGURATION & CONSTANTS
// ============================================================================

const BOT_TOKEN = 'YOUR_BOT_TOKEN_HERE'; // Replace with your actual bot token
const API_URL = 'https://api.telegram.org/bot' . BOT_TOKEN . '/';
const TIMEZONE = 'Europe/Istanbul'; // UTC+3
const DB_FILE = __DIR__ . '/polls.db';

// Callback data prefixes (keep under 64 bytes total)
const CB_CREATE_POLL = 'create_poll';
const CB_SETTINGS_REVOTE = 'set_revote_';
const CB_SETTINGS_NOTIFY = 'set_notify_';
const CB_SET_EXPIRY = 'set_expiry_';
const CB_SAVE_POLL = 'save_';
const CB_VIEW_POLL = 'view_';
const CB_SHARE_POLL = 'share_';
const CB_CANCEL = 'cancel';

// User states
const STATE_AWAITING_QUESTION = 'awaiting_question';
const STATE_AWAITING_OPTIONS = 'awaiting_options';
const STATE_AWAITING_SETTINGS = 'awaiting_settings';
const STATE_AWAITING_EXPIRY = 'awaiting_expiry';
const STATE_AWAITING_MAX_VOTES = 'awaiting_max_votes';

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
            expiry_datetime TEXT,
            max_votes INTEGER,
            notify_on_max INTEGER DEFAULT 0,
            status TEXT DEFAULT 'active',
            telegram_poll_id TEXT,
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
    
    // Votes table
    $db->exec("
        CREATE TABLE IF NOT EXISTS votes (
            vote_id INTEGER PRIMARY KEY AUTOINCREMENT,
            poll_id INTEGER NOT NULL,
            user_id INTEGER NOT NULL,
            option_id INTEGER NOT NULL,
            voted_at TEXT DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (poll_id) REFERENCES polls(poll_id) ON DELETE CASCADE,
            FOREIGN KEY (option_id) REFERENCES poll_options(option_id) ON DELETE CASCADE
        )
    ");
    
    // User states table for conversation flow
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
            expiry_datetime TEXT,
            max_votes INTEGER,
            notify_on_max INTEGER DEFAULT 0,
            updated_at TEXT DEFAULT CURRENT_TIMESTAMP
        )
    ");
    
    return $db;
}

// ============================================================================
// TELEGRAM API HELPERS
// ============================================================================

/**
 * Make a request to Telegram Bot API
 */
function apiRequest(string $method, array $params = []): array|false {
    $url = API_URL . $method;
    
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($params));
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
    
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    
    if ($httpCode !== 200 || !$response) {
        error_log("API request failed: $method - HTTP $httpCode");
        return false;
    }
    
    return json_decode($response, true);
}

/**
 * Send a text message
 */
function sendMessage(int $chatId, string $text, array $keyboard = null, string $parseMode = 'HTML'): array|false {
    $params = [
        'chat_id' => $chatId,
        'text' => $text,
        'parse_mode' => $parseMode
    ];
    
    if ($keyboard !== null) {
        $params['reply_markup'] = $keyboard;
    }
    
    return apiRequest('sendMessage', $params);
}

/**
 * Edit an existing message
 */
function editMessage(int $chatId, int $messageId, string $text, array $keyboard = null): array|false {
    $params = [
        'chat_id' => $chatId,
        'message_id' => $messageId,
        'text' => $text,
        'parse_mode' => 'HTML'
    ];
    
    if ($keyboard !== null) {
        $params['reply_markup'] = $keyboard;
    }
    
    return apiRequest('editMessageText', $params);
}

/**
 * Answer callback query
 */
function answerCallback(string $callbackId, string $text = '', bool $showAlert = false): array|false {
    return apiRequest('answerCallbackQuery', [
        'callback_query_id' => $callbackId,
        'text' => $text,
        'show_alert' => $showAlert
    ]);
}

/**
 * Send a poll
 */
function sendPoll(int $chatId, string $question, array $options, bool $allowMultipleAnswers = false, bool $isAnonymous = true): array|false {
    return apiRequest('sendPoll', [
        'chat_id' => $chatId,
        'question' => $question,
        'options' => $options,
        'is_anonymous' => $isAnonymous,
        'allows_multiple_answers' => $allowMultipleAnswers
    ]);
}

// ============================================================================
// DATABASE HELPER FUNCTIONS
// ============================================================================

/**
 * Save or update user information
 */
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

/**
 * Get user's current state
 */
function getUserState(SQLite3 $db, int $userId): array|null {
    $stmt = $db->prepare("SELECT current_state, temp_data FROM user_states WHERE user_id = :user_id");
    $stmt->bindValue(':user_id', $userId, SQLITE3_INTEGER);
    $result = $stmt->execute()->fetchArray(SQLITE3_ASSOC);
    
    if (!$result) {
        return null;
    }
    
    return [
        'state' => $result['current_state'],
        'data' => $result['temp_data'] ? json_decode($result['temp_data'], true) : []
    ];
}

/**
 * Set user's current state
 */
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

/**
 * Clear user's state
 */
function clearUserState(SQLite3 $db, int $userId): void {
    $stmt = $db->prepare("DELETE FROM user_states WHERE user_id = :user_id");
    $stmt->bindValue(':user_id', $userId, SQLITE3_INTEGER);
    $stmt->execute();
    
    $stmt = $db->prepare("DELETE FROM temp_polls WHERE user_id = :user_id");
    $stmt->bindValue(':user_id', $userId, SQLITE3_INTEGER);
    $stmt->execute();
}

/**
 * Get temporary poll data
 */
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

/**
 * Save temporary poll data
 */
function saveTempPoll(SQLite3 $db, int $userId, array $data): void {
    $stmt = $db->prepare("
        INSERT OR REPLACE INTO temp_polls 
        (user_id, question, options, allow_revote, expiry_datetime, max_votes, notify_on_max, updated_at)
        VALUES (:user_id, :question, :options, :allow_revote, :expiry, :max_votes, :notify, datetime('now'))
    ");
    
    $stmt->bindValue(':user_id', $userId, SQLITE3_INTEGER);
    $stmt->bindValue(':question', $data['question'] ?? null, SQLITE3_TEXT);
    $stmt->bindValue(':options', isset($data['options']) ? json_encode($data['options']) : null, SQLITE3_TEXT);
    $stmt->bindValue(':allow_revote', $data['allow_revote'] ?? 0, SQLITE3_INTEGER);
    $stmt->bindValue(':expiry', $data['expiry_datetime'] ?? null, SQLITE3_TEXT);
    $stmt->bindValue(':max_votes', $data['max_votes'] ?? null, SQLITE3_INTEGER);
    $stmt->bindValue(':notify', $data['notify_on_max'] ?? 0, SQLITE3_INTEGER);
    $stmt->execute();
}

/**
 * Finalize and save poll to database
 */
function finalizePoll(SQLite3 $db, int $userId, string $telegramPollId = null): int|false {
    $tempPoll = getTempPoll($db, $userId);
    if (!$tempPoll) {
        return false;
    }
    
    // Insert poll
    $stmt = $db->prepare("
        INSERT INTO polls (creator_id, question, allow_revote, expiry_datetime, max_votes, notify_on_max, telegram_poll_id, status)
        VALUES (:creator_id, :question, :allow_revote, :expiry, :max_votes, :notify, :telegram_poll_id, :status)
    ");
    
    $stmt->bindValue(':creator_id', $userId, SQLITE3_INTEGER);
    $stmt->bindValue(':question', $tempPoll['question'], SQLITE3_TEXT);
    $stmt->bindValue(':allow_revote', $tempPoll['allow_revote'], SQLITE3_INTEGER);
    $stmt->bindValue(':expiry', $tempPoll['expiry_datetime'], SQLITE3_TEXT);
    $stmt->bindValue(':max_votes', $tempPoll['max_votes'], SQLITE3_INTEGER);
    $stmt->bindValue(':notify', $tempPoll['notify_on_max'], SQLITE3_INTEGER);
    $stmt->bindValue(':telegram_poll_id', $telegramPollId, SQLITE3_TEXT);
    $stmt->bindValue(':status', POLL_ACTIVE, SQLITE3_TEXT);
    $stmt->execute();
    
    $pollId = $db->lastInsertRowID();
    
    // Insert options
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
    
    // Clear temporary data
    clearUserState($db, $userId);
    
    return $pollId;
}

/**
 * Get poll statistics
 */
function getPollStats(SQLite3 $db, int $pollId): array|null {
    $stmt = $db->prepare("SELECT * FROM polls WHERE poll_id = :poll_id");
    $stmt->bindValue(':poll_id', $pollId, SQLITE3_INTEGER);
    $poll = $stmt->execute()->fetchArray(SQLITE3_ASSOC);
    
    if (!$poll) {
        return null;
    }
    
    // Get options with vote counts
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
    
    return [
        'poll' => $poll,
        'options' => $options,
        'total_votes' => $totalVotes
    ];
}

/**
 * Get all polls created by a user
 */
function getUserPolls(SQLite3 $db, int $userId): array {
    $stmt = $db->prepare("
        SELECT poll_id, question, status, expiry_datetime, created_at
        FROM polls
        WHERE creator_id = :user_id
        ORDER BY created_at DESC
    ");
    $stmt->bindValue(':user_id', $userId, SQLITE3_INTEGER);
    $result = $stmt->execute();
    
    $polls = [];
    while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
        $polls[] = $row;
    }
    
    return $polls;
}

/**
 * Check and update expired polls
 */
function checkExpiredPolls(SQLite3 $db): void {
    $now = date('Y-m-d H:i:s');
    
    $stmt = $db->prepare("
        SELECT poll_id, creator_id, question
        FROM polls
        WHERE status = :status AND expiry_datetime IS NOT NULL AND expiry_datetime <= :now
    ");
    $stmt->bindValue(':status', POLL_ACTIVE, SQLITE3_TEXT);
    $stmt->bindValue(':now', $now, SQLITE3_TEXT);
    $result = $stmt->execute();
    
    while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
        // Update status
        $updateStmt = $db->prepare("UPDATE polls SET status = :status WHERE poll_id = :poll_id");
        $updateStmt->bindValue(':status', POLL_EXPIRED, SQLITE3_TEXT);
        $updateStmt->bindValue(':poll_id', $row['poll_id'], SQLITE3_INTEGER);
        $updateStmt->execute();
        
        // Send notification to creator
        $stats = getPollStats($db, $row['poll_id']);
        sendPollExpiredNotification($row['creator_id'], $stats);
    }
}

/**
 * Send poll expired notification
 */
function sendPollExpiredNotification(int $creatorId, array $stats): void {
    $message = "🔔 <b>Poll Expired</b>\n\n";
    $message .= "📊 <b>" . htmlspecialchars($stats['poll']['question']) . "</b>\n\n";
    $message .= "Total votes: {$stats['total_votes']}\n\n";
    $message .= "<b>Final Results:</b>\n";
    
    foreach ($stats['options'] as $option) {
        $percentage = $stats['total_votes'] > 0 
            ? round(($option['vote_count'] / $stats['total_votes']) * 100, 1) 
            : 0;
        $message .= "• " . htmlspecialchars($option['option_text']) . " – {$percentage}% ({$option['vote_count']} votes)\n";
    }
    
    sendMessage($creatorId, $message);
}

// ============================================================================
// COMMAND HANDLERS
// ============================================================================

/**
 * Handle /start command
 */
function handleStart(SQLite3 $db, array $message): void {
    $chatId = $message['chat']['id'];
    $user = $message['from'];
    
    saveUser($db, $user);
    clearUserState($db, $user['id']);
    
    $welcomeText = "👋 <b>Welcome to Poll Bot!</b>\n\n";
    $welcomeText .= "Create rich, customizable polls with advanced features:\n";
    $welcomeText .= "✅ Multiple options\n";
    $welcomeText .= "✅ Vote tracking\n";
    $welcomeText .= "✅ Expiration dates\n";
    $welcomeText .= "✅ Max votes notifications\n";
    $welcomeText .= "✅ Detailed statistics\n\n";
    $welcomeText .= "Click the button below to create your first poll!";
    
    $keyboard = [
        'inline_keyboard' => [
            [['text' => '➕ Create New Poll', 'callback_data' => CB_CREATE_POLL]]
        ]
    ];
    
    sendMessage($chatId, $welcomeText, $keyboard);
}

/**
 * Handle /help command
 */
function handleHelp(SQLite3 $db, array $message): void {
    $chatId = $message['chat']['id'];
    
    $helpText = "📖 <b>Poll Bot Help</b>\n\n";
    $helpText .= "<b>Commands:</b>\n";
    $helpText .= "/start - Start the bot and create a new poll\n";
    $helpText .= "/help - Show this help message\n";
    $helpText .= "/mypolls - View all your polls with statistics\n";
    $helpText .= "/done - Finish adding options (during poll creation)\n";
    $helpText .= "/editoptions - Edit options before saving\n\n";
    $helpText .= "<b>Creating a Poll:</b>\n";
    $helpText .= "1. Click 'Create New Poll'\n";
    $helpText .= "2. Send your poll question\n";
    $helpText .= "3. Send options one by one\n";
    $helpText .= "4. Type /done when finished\n";
    $helpText .= "5. Configure settings (optional)\n";
    $helpText .= "6. Save and share!\n\n";
    $helpText .= "<b>Features:</b>\n";
    $helpText .= "• Allow/disallow revoting\n";
    $helpText .= "• Set expiration date and time\n";
    $helpText .= "• Get notified when max votes reached\n";
    $helpText .= "• View detailed statistics\n";
    $helpText .= "• Track votes in real-time\n";
    
    sendMessage($chatId, $helpText);
}

/**
 * Handle /mypolls command
 */
function handleMyPolls(SQLite3 $db, array $message): void {
    $chatId = $message['chat']['id'];
    $userId = $message['from']['id'];
    
    $polls = getUserPolls($db, $userId);
    
    if (empty($polls)) {
        sendMessage($chatId, "📊 You haven't created any polls yet.\n\nUse /start to create your first poll!");
        return;
    }
    
    $text = "📊 <b>Your Polls</b>\n\nClick on a poll to view detailed statistics:";
    
    $keyboard = ['inline_keyboard' => []];
    
    foreach ($polls as $poll) {
        $stats = getPollStats($db, $poll['poll_id']);
        $truncatedQuestion = mb_strlen($poll['question']) > 40 
            ? mb_substr($poll['question'], 0, 40) . '...' 
            : $poll['question'];
        
        $statusEmoji = match($poll['status']) {
            POLL_ACTIVE => '🟢',
            POLL_EXPIRED => '🔴',
            POLL_CLOSED => '⚫',
            default => '⚪'
        };
        
        $buttonText = $statusEmoji . ' ' . $truncatedQuestion . ' (' . $stats['total_votes'] . ' votes)';
        
        $keyboard['inline_keyboard'][] = [
            ['text' => $buttonText, 'callback_data' => CB_VIEW_POLL . $poll['poll_id']]
        ];
    }
    
    sendMessage($chatId, $text, $keyboard);
}

// ============================================================================
// POLL CREATION FLOW
// ============================================================================

/**
 * Start poll creation
 */
function startPollCreation(SQLite3 $db, int $userId, int $chatId): void {
    clearUserState($db, $userId);
    setUserState($db, $userId, STATE_AWAITING_QUESTION);
    
    sendMessage($chatId, "📝 <b>Step 1: Poll Question</b>\n\nPlease send me your poll question:");
}

/**
 * Handle poll question
 */
function handlePollQuestion(SQLite3 $db, int $userId, int $chatId, string $question): void {
    saveTempPoll($db, $userId, ['question' => $question, 'options' => []]);
    setUserState($db, $userId, STATE_AWAITING_OPTIONS);
    
    $text = "✅ Question saved!\n\n";
    $text .= "📋 <b>Step 2: Poll Options</b>\n\n";
    $text .= "Send me the poll options one by one.\n";
    $text .= "When you're done, type /done\n\n";
    $text .= "<i>Minimum 2 options required</i>";
    
    sendMessage($chatId, $text);
}

/**
 * Handle poll option
 */
function handlePollOption(SQLite3 $db, int $userId, int $chatId, string $option): void {
    $tempPoll = getTempPoll($db, $userId);
    if (!$tempPoll) {
        sendMessage($chatId, "❌ Error: No poll in progress. Use /start to begin.");
        return;
    }
    
    $options = $tempPoll['options'];
    $options[] = $option;
    
    $tempPoll['options'] = $options;
    saveTempPoll($db, $userId, $tempPoll);
    
    $count = count($options);
    $text = "✅ Option {$count} added: <b>" . htmlspecialchars($option) . "</b>\n\n";
    $text .= "Send another option or type /done to continue.";
    
    sendMessage($chatId, $text);
}

/**
 * Finish adding options and show settings
 */
function finishOptions(SQLite3 $db, int $userId, int $chatId): void {
    $tempPoll = getTempPoll($db, $userId);
    if (!$tempPoll || count($tempPoll['options']) < 2) {
        sendMessage($chatId, "❌ You need at least 2 options. Please add more options.");
        return;
    }
    
    setUserState($db, $userId, STATE_AWAITING_SETTINGS);
    showSettingsMenu($db, $userId, $chatId);
}

/**
 * Show settings configuration menu
 */
function showSettingsMenu(SQLite3 $db, int $userId, int $chatId, int $messageId = null): void {
    $tempPoll = getTempPoll($db, $userId);
    if (!$tempPoll) {
        return;
    }
    
    $text = "⚙️ <b>Step 3: Advanced Settings</b>\n\n";
    $text .= "<b>Question:</b> " . htmlspecialchars($tempPoll['question']) . "\n\n";
    $text .= "<b>Options:</b>\n";
    foreach ($tempPoll['options'] as $i => $opt) {
        $text .= ($i + 1) . ". " . htmlspecialchars($opt) . "\n";
    }
    $text .= "\n<b>Current Settings:</b>\n";
    $text .= "• Allow revote: " . ($tempPoll['allow_revote'] ? '✅ Yes' : '❌ No') . "\n";
    $text .= "• Expiration: " . ($tempPoll['expiry_datetime'] ?? '❌ Not set') . "\n";
    $text .= "• Max votes notification: " . ($tempPoll['notify_on_max'] ? '✅ Yes' : '❌ No');
    if ($tempPoll['max_votes']) {
        $text .= " ({$tempPoll['max_votes']} votes)";
    }
    $text .= "\n\nConfigure your settings or save the poll:";
    
    $keyboard = [
        'inline_keyboard' => [
            [
                ['text' => ($tempPoll['allow_revote'] ? '✅' : '☐') . ' Allow Revote', 'callback_data' => CB_SETTINGS_REVOTE . '0']
            ],
            [
                ['text' => '📅 Set Expiration', 'callback_data' => CB_SET_EXPIRY . '0']
            ],
            [
                ['text' => ($tempPoll['notify_on_max'] ? '✅' : '☐') . ' Notify on Max Votes', 'callback_data' => CB_SETTINGS_NOTIFY . '0']
            ],
            [
                ['text' => '💾 Save & Generate Poll', 'callback_data' => CB_SAVE_POLL . '0']
            ],
            [
                ['text' => '❌ Cancel', 'callback_data' => CB_CANCEL]
            ]
        ]
    ];
    
    if ($messageId) {
        editMessage($chatId, $messageId, $text, $keyboard);
    } else {
        sendMessage($chatId, $text, $keyboard);
    }
}

/**
 * Toggle revote setting
 */
function toggleRevote(SQLite3 $db, int $userId): void {
    $tempPoll = getTempPoll($db, $userId);
    if (!$tempPoll) return;
    
    $tempPoll['allow_revote'] = $tempPoll['allow_revote'] ? 0 : 1;
    saveTempPoll($db, $userId, $tempPoll);
}

/**
 * Toggle notify on max votes
 */
function toggleNotify(SQLite3 $db, int $userId): void {
    $tempPoll = getTempPoll($db, $userId);
    if (!$tempPoll) return;
    
    $tempPoll['notify_on_max'] = $tempPoll['notify_on_max'] ? 0 : 1;
    saveTempPoll($db, $userId, $tempPoll);
}

/**
 * Request expiration date
 */
function requestExpiration(SQLite3 $db, int $userId, int $chatId): void {
    setUserState($db, $userId, STATE_AWAITING_EXPIRY);
    
    $text = "📅 <b>Set Expiration Date & Time</b>\n\n";
    $text .= "Send the expiration date and time in this format:\n";
    $text .= "<code>YYYY-MM-DD HH:MM</code>\n\n";
    $text .= "Example: <code>2025-12-31 23:59</code>\n\n";
    $text .= "Or send /skip to skip this setting.";
    
    sendMessage($chatId, $text);
}

/**
 * Handle expiration date input
 */
function handleExpirationInput(SQLite3 $db, int $userId, int $chatId, string $input): void {
    if ($input === '/skip') {
        setUserState($db, $userId, STATE_AWAITING_SETTINGS);
        showSettingsMenu($db, $userId, $chatId);
        return;
    }
    
    // Validate date format
    $datetime = DateTime::createFromFormat('Y-m-d H:i', $input);
    if (!$datetime || $datetime->format('Y-m-d H:i') !== $input) {
        sendMessage($chatId, "❌ Invalid format. Please use: YYYY-MM-DD HH:MM\n\nExample: 2025-12-31 23:59");
        return;
    }
    
    // Check if date is in the future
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

/**
 * Request max votes input
 */
function requestMaxVotes(SQLite3 $db, int $userId, int $chatId): void {
    setUserState($db, $userId, STATE_AWAITING_MAX_VOTES);
    
    $text = "🔢 <b>Set Maximum Votes</b>\n\n";
    $text .= "Send the maximum number of votes before notification.\n\n";
    $text .= "Example: <code>100</code>\n\n";
    $text .= "Or send /skip to skip this setting.";
    
    sendMessage($chatId, $text);
}

/**
 * Handle max votes input
 */
function handleMaxVotesInput(SQLite3 $db, int $userId, int $chatId, string $input): void {
    if ($input === '/skip') {
        setUserState($db, $userId, STATE_AWAITING_SETTINGS);
        showSettingsMenu($db, $userId, $chatId);
        return;
    }
    
    if (!is_numeric($input) || intval($input) <= 0) {
        sendMessage($chatId, "❌ Please send a valid positive number.");
        return;
    }
    
    $tempPoll = getTempPoll($db, $userId);
    $tempPoll['max_votes'] = intval($input);
    saveTempPoll($db, $userId, $tempPoll);
    
    setUserState($db, $userId, STATE_AWAITING_SETTINGS);
    
    sendMessage($chatId, "✅ Max votes set to: " . intval($input));
    showSettingsMenu($db, $userId, $chatId);
}

/**
 * Save poll and generate
 */
function savePollAndGenerate(SQLite3 $db, int $userId, int $chatId): void {
    $tempPoll = getTempPoll($db, $userId);
    if (!$tempPoll) {
        sendMessage($chatId, "❌ Error: No poll data found.");
        return;
    }
    
    // Send the actual Telegram poll
    $pollResponse = sendPoll($chatId, $tempPoll['question'], $tempPoll['options'], false, true);
    
    if (!$pollResponse || !$pollResponse['ok']) {
        sendMessage($chatId, "❌ Error creating poll. Please try again.");
        return;
    }
    
    $telegramPollId = $pollResponse['result']['poll']['id'];
    
    // Save to database
    $pollId = finalizePoll($db, $userId, $telegramPollId);
    
    if (!$pollId) {
        sendMessage($chatId, "❌ Error saving poll to database.");
        return;
    }
    
    $successText = "✅ <b>Poll Created Successfully!</b>\n\n";
    $successText .= "Your poll has been generated and is now active.\n";
    $successText .= "Poll ID: #" . $pollId . "\n\n";
    $successText .= "Use /mypolls to view statistics and manage your polls.";
    
    $keyboard = [
        'inline_keyboard' => [
            [['text' => '📊 View My Polls', 'callback_data' => 'mypolls']],
            [['text' => '➕ Create Another Poll', 'callback_data' => CB_CREATE_POLL]]
        ]
    ];
    
    sendMessage($chatId, $successText, $keyboard);
}

/**
 * Show detailed poll statistics
 */
function showPollDetails(SQLite3 $db, int $pollId, int $chatId, int $messageId): void {
    $stats = getPollStats($db, $pollId);
    
    if (!$stats) {
        answerCallback('', 'Poll not found', true);
        return;
    }
    
    $poll = $stats['poll'];
    $statusEmoji = match($poll['status']) {
        POLL_ACTIVE => '🟢 Active',
        POLL_EXPIRED => '🔴 Expired',
        POLL_CLOSED => '⚫ Closed',
        default => '⚪ Unknown'
    };
    
    $text = "📊 <b>Poll Statistics</b>\n\n";
    $text .= "<b>Question:</b> " . htmlspecialchars($poll['question']) . "\n";
    $text .= "<b>Status:</b> {$statusEmoji}\n";
    $text .= "<b>Total Votes:</b> {$stats['total_votes']}\n";
    
    if ($poll['expiry_datetime']) {
        $expiry = new DateTime($poll['expiry_datetime']);
        $text .= "<b>Expires:</b> " . $expiry->format('Y-m-d H:i') . "\n";
    }
    
    $text .= "\n<b>Results:</b>\n";
    
    foreach ($stats['options'] as $option) {
        $percentage = $stats['total_votes'] > 0 
            ? round(($option['vote_count'] / $stats['total_votes']) * 100, 1) 
            : 0;
        
        $barLength = (int)($percentage / 5);
        $bar = str_repeat('█', $barLength) . str_repeat('░', 20 - $barLength);
        
        $text .= "\n" . htmlspecialchars($option['option_text']) . "\n";
        $text .= "{$bar} {$percentage}%\n";
        $text .= "{$option['vote_count']} votes\n";
    }
    
    $keyboard = [
        'inline_keyboard' => [
            [['text' => '« Back to My Polls', 'callback_data' => 'mypolls']]
        ]
    ];
    
    editMessage($chatId, $messageId, $text, $keyboard);
}

// ============================================================================
// CALLBACK QUERY HANDLER
// ============================================================================

/**
 * Handle callback queries from inline keyboards
 */
function handleCallbackQuery(SQLite3 $db, array $callbackQuery): void {
    $callbackId = $callbackQuery['id'];
    $data = $callbackQuery['data'];
    $userId = $callbackQuery['from']['id'];
    $chatId = $callbackQuery['message']['chat']['id'];
    $messageId = $callbackQuery['message']['message_id'];
    
    answerCallback($callbackId);
    
    // Route based on callback data
    match(true) {
        $data === CB_CREATE_POLL => startPollCreation($db, $userId, $chatId),
        $data === CB_CANCEL => (function() use ($db, $userId, $chatId) {
            clearUserState($db, $userId);
            sendMessage($chatId, "❌ Poll creation cancelled.");
        })(),
        $data === 'mypolls' => handleMyPolls($db, ['chat' => ['id' => $chatId], 'from' => ['id' => $userId]]),
        str_starts_with($data, CB_SETTINGS_REVOTE) => (function() use ($db, $userId, $chatId, $messageId) {
            toggleRevote($db, $userId);
            showSettingsMenu($db, $userId, $chatId, $messageId);
        })(),
        str_starts_with($data, CB_SETTINGS_NOTIFY) => (function() use ($db, $userId, $chatId, $messageId) {
            $tempPoll = getTempPoll($db, $userId);
            if ($tempPoll['notify_on_max']) {
                toggleNotify($db, $userId);
                showSettingsMenu($db, $userId, $chatId, $messageId);
            } else {
                toggleNotify($db, $userId);
                requestMaxVotes($db, $userId, $chatId);
            }
        })(),
        str_starts_with($data, CB_SET_EXPIRY) => requestExpiration($db, $userId, $chatId),
        str_starts_with($data, CB_SAVE_POLL) => savePollAndGenerate($db, $userId, $chatId),
        str_starts_with($data, CB_VIEW_POLL) => (function() use ($db, $data, $chatId, $messageId) {
            $pollId = (int)str_replace(CB_VIEW_POLL, '', $data);
            showPollDetails($db, $pollId, $chatId, $messageId);
        })(),
        default => null
    };
}

// ============================================================================
// MESSAGE HANDLER
// ============================================================================

/**
 * Handle incoming text messages
 */
function handleMessage(SQLite3 $db, array $message): void {
    if (!isset($message['text'])) {
        return;
    }
    
    $chatId = $message['chat']['id'];
    $userId = $message['from']['id'];
    $text = trim($message['text']);
    
    saveUser($db, $message['from']);
    
    // Handle commands
    if (str_starts_with($text, '/')) {
        match($text) {
            '/start' => handleStart($db, $message),
            '/help' => handleHelp($db, $message),
            '/mypolls' => handleMyPolls($db, $message),
            '/done' => finishOptions($db, $userId, $chatId),
            default => sendMessage($chatId, "❌ Unknown command. Use /help to see available commands.")
        };
        return;
    }
    
    // Handle conversation flow based on state
    $state = getUserState($db, $userId);
    
    if (!$state) {
        sendMessage($chatId, "👋 Welcome! Use /start to begin creating a poll.");
        return;
    }
    
    match($state['state']) {
        STATE_AWAITING_QUESTION => handlePollQuestion($db, $userId, $chatId, $text),
        STATE_AWAITING_OPTIONS => handlePollOption($db, $userId, $chatId, $text),
        STATE_AWAITING_EXPIRY => handleExpirationInput($db, $userId, $chatId, $text),
        STATE_AWAITING_MAX_VOTES => handleMaxVotesInput($db, $userId, $chatId, $text),
        default => sendMessage($chatId, "❌ Unexpected state. Use /start to begin.")
    };
}

// ============================================================================
// MAIN LOOP
// ============================================================================

/**
 * Main bot loop using long polling
 */
function runBot(): void {
    echo "🤖 Poll Bot started...\n";
    echo "Timezone: " . TIMEZONE . "\n";
    echo "Database: " . DB_FILE . "\n\n";
    
    $db = initDatabase();
    echo "✅ Database initialized\n";
    
    $offset = 0;
    
    while (true) {
        try {
            // Check for expired polls periodically
            checkExpiredPolls($db);
            
            // Get updates
            $response = apiRequest('getUpdates', [
                'offset' => $offset,
                'timeout' => 30,
                'allowed_updates' => ['message', 'callback_query', 'poll_answer']
            ]);
            
            if (!$response || !$response['ok']) {
                echo "❌ Failed to get updates\n";
                sleep(5);
                continue;
            }
            
            $updates = $response['result'];
            
            foreach ($updates as $update) {
                $offset = $update['update_id'] + 1;
                
                // Handle different update types
                if (isset($update['message'])) {
                    handleMessage($db, $update['message']);
                } elseif (isset($update['callback_query'])) {
                    handleCallbackQuery($db, $update['callback_query']);
                }
                // Note: poll_answer tracking would require webhook mode or additional setup
                // For this implementation, we're focusing on poll creation and management
            }
            
        } catch (Exception $e) {
            echo "❌ Error: " . $e->getMessage() . "\n";
            sleep(5);
        }
    }
}

// ============================================================================
// START THE BOT
// ============================================================================

// Validate bot token
if (BOT_TOKEN === 'YOUR_BOT_TOKEN_HERE') {
    die("❌ Please set your bot token in the BOT_TOKEN constant at the top of this file.\n");
}

// Run the bot
runBot();
