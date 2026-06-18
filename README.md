# Telegram Poll Bot

A single-file, production-ready Telegram bot (PHP) for creating and managing rich, customizable polls with **live vote tracking**, expiration handling, quiz mode, inline sharing, and detailed statistics.
The bot uses long polling and persists all data in a local SQLite database.

> **Architecture note:** polls are rendered as a **bot message + an inline keyboard of option buttons**, and voting happens through callback queries. This (rather than Telegram's native `sendPoll`) is what lets vote tracking, anonymity control, multiple answers, quiz mode and inline sharing all work together — native anonymous polls emit no vote updates and can't be shared via inline mode.

---

## Features

- Multi-step poll creation flow:
  - Ask a question
  - Add options one-by-one
  - Finish with `/done`
- Poll settings:
  - Allow / disallow re-voting per poll
  - **Anonymous or public** voters
  - **Single or multiple** answers
  - **Quiz mode** (correct answer + optional explanation)
  - Optional expiration date & time
  - Optional max-votes threshold with a one-time alert to the creator
- Live vote tracking & statistics:
  - Real-time totals per option, percentages and ASCII bar chart
  - Results update in every chat the poll was shared to
  - Active / expired / closed status
- Poll management (`/mypolls`):
  - Inspect detailed statistics
  - **Close / reopen / delete**
  - **Edit** question or replace options
  - **CSV export** of results (plus a voter breakdown for public polls)
- Sharing:
  - **Inline mode** — type `@yourbot` in any chat to post a poll
  - 📤 Share button on every poll
- Persistence:
  - Users, polls, options, votes and message references in SQLite (`polls.db`, WAL mode)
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

The bot token is read from the **`BOT_TOKEN` environment variable** (recommended), falling back to the constant in `telegram_poll_bot.php`:

```bash
export BOT_TOKEN="123456:ABC-DEF..."   # from @BotFather
php telegram_poll_bot.php
```

Other settings are at the top of `telegram_poll_bot.php`:

```php
const TIMEZONE = 'Europe/Istanbul';     // Set your desired timezone
const DB_FILE  = __DIR__ . '/polls.db'; // SQLite database file path
```

1. **Set `BOT_TOKEN`** — preferably via the environment variable so it never lands in source control. (`.gitignore` already excludes `polls.db`, `.env` and logs.)

2. **Enable inline mode** — in @BotFather, send `/setinline` for your bot so the 📤 Share button and `@yourbot` inline sharing work.

3. **Adjust `TIMEZONE` (optional)** — e.g. `Europe/Berlin`, `Asia/Tehran`. Used for storing/comparing expiration timestamps and display.

4. **Database file location** — by default `polls.db` is created next to the script; change `DB_FILE` to any writable path.

The bot terminates immediately if `BOT_TOKEN` is left as the default placeholder.

---

## Database

The bot automatically initializes the following SQLite tables (if they do not exist):

- `users`  
  - `user_id`, `username`, `first_name`, `last_name`, `created_at`
- `polls`  
  - `poll_id`, `creator_id`, `question`, `allow_revote`, `is_anonymous`,
    `allows_multiple`, `is_quiz`, `correct_option_index`, `quiz_explanation`,
    `expiry_datetime`, `max_votes`, `notify_on_max`, `max_notified`,
    `status`, `closed_at`, `created_at`
- `poll_options`  
  - `option_id`, `poll_id`, `option_text`, `option_index`
- `votes`  
  - `vote_id`, `poll_id`, `user_id`, `option_id`, `voted_at` — `UNIQUE(poll_id, user_id, option_id)`
- `message_refs`  
  - `ref_id`, `poll_id`, `chat_id`, `message_id`, `inline_message_id` — every place a poll is rendered, so results refresh everywhere
- `user_states`, `temp_polls` — conversation state and in-progress drafts

`PRAGMA foreign_keys = ON` is enabled so deleting a poll cascades to its options and votes. All relations are handled by the bot logic; you do not need to manage the database manually.

---

## How It Works

The bot uses **long polling**:

1. `runBot()` starts an infinite loop.
2. On each iteration, the bot:
   - Calls `checkExpiredPolls($db)` to update poll statuses and send expiration notifications.
   - Calls `getUpdates` with a moving `offset` to retrieve new Telegram updates.
   - Routes each update to:
     - `handleMessage()` for regular messages and commands
     - `handleCallbackQuery()` for button presses (incl. votes)
     - `handleInlineQuery()` / `handleChosenInlineResult()` for inline sharing

`allowed_updates` is set to `message`, `callback_query`, `inline_query` and `chosen_inline_result`. User-specific state is stored in SQLite, allowing multi-step conversations without external cache or sessions.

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
  - `/start` – Start the bot and create a new poll (also handles `poll_<id>` deep links)
  - `/help` – Show help
  - `/mypolls` – List all your polls
  - `/done` – Finish adding options during poll creation
  - `/cancel` – Cancel the current operation
  - `/export <id>` – Export a poll's results as CSV
- Short walkthrough of creating and managing polls
- Feature overview (revote, anonymity, multiple answers, quiz, expiration, max votes, statistics)

### `/mypolls`

- Fetches all polls created by the user (`getUserPolls()`).
- Sends a list with inline buttons; each button opens detailed statistics for a specific poll.

If the user has no polls yet, an informative message is shown guiding them to `/start`.

> Commands work in groups too: a trailing `@botname` (e.g. `/mypolls@yourbot`) is stripped before routing. `/cancel` clears any in-progress creation or edit at any point.

---

## Poll Creation Flow

The multi-step flow is state-based. The bot uses internal state constants:

- `STATE_AWAITING_QUESTION`
- `STATE_AWAITING_OPTIONS`
- `STATE_AWAITING_SETTINGS`
- `STATE_AWAITING_EXPIRY`
- `STATE_AWAITING_MAX_VOTES`
- `STATE_AWAITING_QUIZ_EXPLANATION`
- `STATE_AWAITING_EDIT_QUESTION`
- `STATE_AWAITING_EDIT_OPTIONS`

Input is validated against Telegram's limits: the question must be ≤ `MAX_QUESTION_LEN` (300) characters, each option ≤ `MAX_OPTION_LEN` (100) characters, and a poll needs between `MIN_OPTIONS` (2) and `MAX_OPTIONS` (10) options.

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
   - Anonymous or public; single or multiple answers
   - Quiz mode (pick the correct option + optional explanation)
   - Set expiration
   - Configure max votes and notifications
6. When confirmed, the bot:
   - Saves the poll and options in SQLite (transactionally)
   - Renders the poll as a message with option buttons (`renderPollContent()`)
   - Shows a summary with a 📤 Share button (inline mode)

---

## Poll Settings

All settings are configured from the inline settings menu (`showSettingsMenu()`) shown after `/done`. Each toggle has its own callback constant.

### Revote (`CB_TGL_REVOTE`)

- Per-poll flag `allow_revote` determines whether users may change or withdraw their vote.
- With revote **off**, a second tap is rejected; with revote **on**, tapping a different option moves the vote and tapping the same option withdraws it.

### Anonymous vs. public (`CB_TGL_ANON`)

- `is_anonymous` (default on) hides voter identities.
- When **off**, the creator can see a 👁 *Who voted* breakdown (`showVoters()`) and the CSV export includes per-voter rows.

### Single vs. multiple answers (`CB_TGL_MULTI`)

- `allows_multiple` lets a user select several options; tapping a selected option toggles it off.
- Mutually exclusive with quiz mode (enabling quiz disables multiple).

### Quiz mode (`CB_TGL_QUIZ` / `CB_QUIZ_CORRECT`)

- `is_quiz` turns the poll into a single-answer quiz with a required `correct_option_index` (tap a number in the settings to set it) and an optional `quiz_explanation`.
- Voters get instant ✅ Correct / ❌ Wrong feedback (plus the explanation) when they answer.

### Expiration (`CB_SET_EXPIRY`)

- Optional `expiry_datetime` (format `YYYY-MM-DD HH:MM`, must be in the future).
- `checkExpiredPolls($db)` runs each loop iteration and, for polls past their expiry:
  - Marks them `expired` and stamps `closed_at`.
  - Refreshes every rendered copy via `updatePollMessages()`.
  - Sends a final-results notification to the creator.

### Max votes & notifications (`CB_TGL_NOTIFY`)

- Optional `max_votes` threshold with `notify_on_max`.
- After each recorded vote, `checkMaxVotesNotification()` compares the live total to the threshold and alerts the creator **once** (guarded by the `max_notified` flag).

---

## Statistics & Management

When a user selects a poll from `/mypolls`, the bot calls:

- `getPollStats()` to aggregate poll metadata, per-option vote counts and the total.
- `showPollDetails()` to format and send:
  - Question text
  - Status (Active / Expired / Closed) with icon
  - Total votes
  - Optional expiration time
  - For each option: text, vote count, percentage, and a `█`/`░` bar graph

The detail view's inline keyboard exposes management actions (creator-only, ownership is checked on every action):

- **🔒 Close / 🔓 Reopen** — `setPollStatus()` flips `status` and refreshes all rendered copies.
- **✏️ Edit** — `showEditMenu()` → edit the question (`CB_EDITQ`) or replace all options (`CB_EDITO`). Replacing options resets votes.
- **📤 Share** — `switch_inline_query` to post the poll into another chat (see *Sharing* below).
- **📄 Export CSV** — `exportPollCsv()` sends a CSV document of the results (and per-voter rows for public polls).
- **👁 Who voted** — `showVoters()`, shown only for public (non-anonymous) polls.
- **🗑 Delete** — confirms, then cascades the delete to options and votes.
- **« Back to My Polls** — returns to the list.

---

## Sharing (inline mode)

Polls are designed to be shared and tracked anywhere:

- Enable inline mode once in @BotFather with `/setinline`.
- The **📤 Share** button uses `switch_inline_query`, opening a chat picker; typing `@yourbot` in any chat lists your active polls (`handleInlineQuery()`).
- Choosing a result posts the poll; `handleChosenInlineResult()` records its `inline_message_id`.
- A `/start poll_<id>` **deep link** renders an existing poll into the current chat.

Every place a poll appears — the creator's chat, groups, and inline-shared copies — is tracked in `message_refs`. After any vote or status change, `updatePollMessages()` re-renders all of them so results stay in sync.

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

- The script uses **long polling** only (no webhook mode) and runs as a single process — run exactly one instance per token.
- Votes are tracked via the bot's own option buttons (callback queries), so they work for anonymous, public, multiple-answer and quiz polls alike, in private chats, groups and inline-shared copies.
- Editing a poll's options resets its votes (the old options, and their votes, are replaced).
- You can extend the script by:
  - Adding admin commands (e.g. global stats)
  - Supporting multiple languages (i18n)
  - Webhook mode for lower latency / horizontal scaling
  - Scheduled publishing and pre-expiry reminders

---

## License

Released under the **MIT License** — Copyright (c) 2025 Shahin ILDEREMI. See the [LICENSE](LICENSE) file for the full text.
