# Telegram Poll Bot

A single-file, production-ready Telegram bot (PHP) for creating and managing rich, customizable polls with vote tracking, expiration handling, and detailed statistics.  
The bot uses long polling and persists all data in a local SQLite database.

---

## Features

- Multi-step poll creation flow:
  - Ask a question
  - Add options one-by-one
  - Finish with `/done`
  - Optional editing of options via `/editoptions`
- Advanced poll settings:
  - Allow / disallow re-voting per poll
  - Optional expiration date & time
  - Optional max votes threshold with notification
- Vote tracking & statistics:
  - Total votes per option
  - Percentages and ASCII bar chart
  - Active / expired / closed status
- Poll management:
  - `/mypolls` shows all polls created by a user
  - Inline buttons to inspect poll details and stats
- Persistence:
  - Users, polls, options, and votes stored in SQLite (`polls.db`)
- Single-file deployment:
  - No framework required
  - Easy to run with `php telegram_poll_bot.php`

---

## Requirements

- PHP 8.0+
- Enabled extensions:
  - `SQLite3`
  - `curl`
- A Telegram Bot token from [@BotFather](https://t.me/BotFather)
- CLI access on a host where PHP can run continuously (VPS, server, etc.)

---

## Configuration

All configuration is at the top of `telegram_poll_bot.php`:

```php
const BOT_TOKEN = 'YOUR_BOT_TOKEN_HERE'; // Replace with your actual bot token
const API_URL   = 'https://api.telegram.org/bot' . BOT_TOKEN . '/';
const TIMEZONE  = 'Europe/Istanbul';     // Set your desired timezone
const DB_FILE   = __DIR__ . '/polls.db'; // SQLite database file path
```

1. **Set `BOT_TOKEN`**  
   Get a token from BotFather and paste it into `BOT_TOKEN`.

2. **Adjust `TIMEZONE` (optional)**  
   Change to your local timezone (e.g. `Europe/Berlin`, `Asia/Tehran`).  
   The bot uses this for:
   - Storing and comparing expiration timestamps
   - Displaying “Expires at …” in statistics

3. **Database file location**  
   By default, `polls.db` is created in the same directory as the script.  
   You can change `DB_FILE` to any writable path if needed.

The bot will terminate immediately if `BOT_TOKEN` is left as the default placeholder.

---

## Database

The bot automatically initializes the following SQLite tables (if they do not exist):

- `users`  
  - `user_id`, `username`, `first_name`, `last_name`, `created_at`
- `polls`  
  - `poll_id`, `creator_id`, `question`, `allow_revote`, `expiry_datetime`,
    `max_votes`, `notify_on_max`, `status`, `telegram_poll_id`, `created_at`
- `poll_options`  
  - `option_id`, `poll_id`, `option_text`, `option_index`
- `votes`  
  - `vote_id`, `poll_id`, `user_id`, `option_id`, `voted_at`

All relations are handled by the bot logic; you do not need to manage the database manually.

---

## How It Works

The bot uses **long polling**:

1. `runBot()` starts an infinite loop.
2. On each iteration, the bot:
   - Calls `checkExpiredPolls($db)` to update poll statuses and send expiration notifications.
   - Calls `getUpdates` with a moving `offset` to retrieve new Telegram updates.
   - Routes each update to:
     - `handleMessage()` for regular messages and commands
     - `handleCallbackQuery()` for button presses (inline keyboard)

User-specific state is stored in SQLite, allowing multi-step conversations without external cache or sessions.

---

## Running the Bot

### 1. Basic Run (manual)

```bash
php telegram_poll_bot.php
```

You should see console output similar to:

```text
🤖 Poll Bot started...
Timezone: Europe/Istanbul
Database: /path/to/polls.db
✅ Database initialized
```

Leave this process running to keep the bot responsive.

### 2. Running in the Background

You can keep the bot process alive using common tools:

- `screen` or `tmux`
- `nohup`:
  ```bash
  nohup php telegram_poll_bot.php > poll_bot.log 2>&1 &
  ```
- `systemd` (recommended for production) with a service unit that calls `php /path/to/telegram_poll_bot.php`

---

## Bot Commands & User Flow

### `/start`

- Registers/updates the user in the `users` table.
- Clears any previous state for the user.
- Sends a welcome message with a button:

  - **“Create New Poll”** → triggers the poll creation flow via a callback (`CB_CREATE_POLL`).

### `/help`

Shows usage instructions:

- Available commands:
  - `/start` – Start the bot and create a new poll
  - `/help` – Show help
  - `/mypolls` – List all your polls
  - `/done` – Finish adding options during poll creation
  - `/editoptions` – Edit options before saving
- Short walkthrough of creating and managing polls
- Feature overview (revote, expiration, max votes, statistics, etc.)

### `/mypolls`

- Fetches all polls created by the user (`getUserPolls()`).
- Sends a list with inline buttons; each button opens detailed statistics for a specific poll.

If the user has no polls yet, an informative message is shown guiding them to `/start`.

---

## Poll Creation Flow

The multi-step flow is state-based. The bot uses internal constants like:

- `STATE_AWAITING_QUESTION`
- `STATE_AWAITING_OPTIONS`
- `STATE_AWAITING_SETTINGS`
- `STATE_AWAITING_EXPIRY`
- `STATE_AWAITING_MAX_VOTES`

The typical flow:

1. User presses “Create New Poll” (or `/start` → button).
2. Bot sets state to `STATE_AWAITING_QUESTION` and asks:
   - “Step 1: Send your poll question.”
3. User sends the question text.
4. Bot moves to `STATE_AWAITING_OPTIONS`, asking for options:
   - User sends options one per message.
   - When done, user types `/done`.
5. Bot offers settings:
   - Allow or disallow revoting
   - Set expiration
   - Configure max votes and notifications
6. When confirmed, the bot:
   - Saves the poll and options in SQLite
   - Sends a summary with buttons (e.g. view or share poll)
   - Calls Telegram’s `sendPoll` to display the poll to the chat

---

## Poll Settings

### Revote

- Per-poll flag `allow_revote` determines whether users may change their vote.
- UI controlled via inline callback buttons (`CB_SETTINGS_REVOTE`).

### Expiration

- Optional `expiry_datetime`.
- `checkExpiredPolls($db)` periodically:
  - Finds polls where `expiry_datetime <= now` and `status = 'active'`.
  - Marks them as expired.
  - Sends a notification to the poll creator.

### Max Votes & Notifications

- Optional `max_votes` per poll.
- Total votes are tracked via the `votes` table.
- When `total_votes >= max_votes` and `notify_on_max = 1`, the bot notifies the poll creator.

---

## Statistics & Management

When a user selects a poll from `/mypolls`, the bot calls:

- `getPollStats()` to aggregate:
  - Poll metadata
  - Vote counts per option
  - Total votes
- `showPollDetails()` to format and send:

  - Question text
  - Status (Active / Expired / Closed) with icon
  - Total votes
  - Optional expiration time
  - For each option:
    - Text
    - Vote count
    - Percentage
    - Bar graph using `█`/`░`

Inline keyboards allow the user to navigate back to `/mypolls`.

---

## Logging & Error Handling

- The script prints status and error messages to STDOUT/STDERR.
- On network or API errors, the main loop:
  - Logs a message
  - Waits a few seconds
  - Continues polling
- SQLite operations use exceptions; initialization ensures all tables are created before the main loop starts.

For production, redirect output to a log file or use a process supervisor to capture logs.

---

## Security Notes

- Keep `BOT_TOKEN` secret and do not commit it to public repositories.
- Ensure `polls.db` is not publicly accessible via HTTP.
- Run the script under a non-privileged OS user where possible.

---

## Limitations & Extensions

- The script currently uses **long polling** only (no webhook mode).
- Poll vote tracking is based on internal logic and Telegram updates; deeper `poll_answer` tracking would require additional setup.
- You can extend the script by:
  - Adding admin commands (e.g. global stats)
  - Supporting multiple languages
  - Integrating with external dashboards or export tools

---

## License

Specify your preferred license here (e.g. MIT, GPL, proprietary), or leave this section out if handled elsewhere.
