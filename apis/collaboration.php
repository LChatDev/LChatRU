<?php
declare(strict_types=1);
if (!defined('LCHAT_INTERNAL')) { http_response_code(404); exit; }

function collaboration_poll_state(int $messageId, int $uid): array {
    $poll = one('SELECT message_id, question, multi_choice, closes_at FROM chat_polls WHERE message_id = ?', [$messageId]);
    if (!$poll) return [];
    $options = query('SELECT o.id, o.label, COUNT(v.user_id) AS votes, MAX(CASE WHEN v.user_id = ? THEN 1 ELSE 0 END) AS selected FROM chat_poll_options o LEFT JOIN chat_poll_votes v ON v.option_id = o.id WHERE o.message_id = ? GROUP BY o.id, o.label ORDER BY o.id', [$uid, $messageId])->fetchAll();
    $total = 0;
    foreach ($options as &$option) { $option['id'] = (int)$option['id']; $option['votes'] = (int)$option['votes']; $option['selected'] = (bool)$option['selected']; $total += $option['votes']; }
    unset($option);
    return ['poll' => ['question' => $poll['question'], 'multi_choice' => (bool)$poll['multi_choice'], 'closes_at' => $poll['closes_at'], 'closed' => $poll['closes_at'] !== null && $poll['closes_at'] <= stamp(), 'total_votes' => $total, 'options' => $options]];
}

function collaboration_message_metadata(array $rows, int $uid): array {
    if (!$rows) return [];
    $ids = array_values(array_unique(array_map(static fn($row) => (int)$row['id'], $rows)));
    $marks = implode(',', array_fill(0, count($ids), '?'));
    $polls = query('SELECT message_id FROM chat_polls WHERE message_id IN (' . $marks . ')', $ids)->fetchAll();
    $bookmarks = query('SELECT message_id FROM message_bookmarks WHERE user_id = ? AND message_id IN (' . $marks . ')', array_merge([$uid], $ids))->fetchAll();
    $pollIds = array_map(static fn($row) => (int)$row['message_id'], $polls);
    $bookmarked = array_fill_keys(array_map(static fn($row) => (int)$row['message_id'], $bookmarks), true);
    $result = [];
    foreach ($rows as &$row) {
        $id = (int)$row['id'];
        $row['bookmarked'] = isset($bookmarked[$id]);
        if (in_array($id, $pollIds, true)) $row['poll_state'] = collaboration_poll_state($id, $uid);
        $result[] = $row;
    }
    unset($row);
    return $result;
}

function collaboration_api(string $action, array $data, int $uid, array $chat): never {
    $chatId = (int)$chat['id'];
    if ($action === 'poll.create') {
        if ($chat['kind'] === 'channel' && $chat['role'] !== 'owner') fail(403, 'Публиковать в канале может только владелец.');
        rate('poll-create:' . $uid, 20, 60);
        $question = field($data, 'question', 2, 300);
        $raw = $data['options'] ?? null;
        if (!is_array($raw) || count($raw) < 2 || count($raw) > 10) fail(422, 'В опросе должно быть от 2 до 10 вариантов.');
        $options = [];
        foreach ($raw as $item) {
            if (!is_string($item)) fail(422, 'Проверьте варианты ответа.');
            $label = trim($item);
            if (mb_strlen($label, 'UTF-8') < 1 || mb_strlen($label, 'UTF-8') > 100) fail(422, 'Вариант ответа должен содержать от 1 до 100 символов.');
            if (!in_array($label, $options, true)) $options[] = $label;
        }
        if (count($options) < 2) fail(422, 'Добавьте минимум два разных варианта ответа.');
        $nonce = field($data, 'nonce', 16, 64);
        if (!preg_match('/^[a-zA-Z0-9_-]+$/D', $nonce)) fail(422, 'Некорректный идентификатор опроса.');
        $multi = !empty($data['multi_choice']) ? 1 : 0;
        $closesAt = null;
        if (!empty($data['closes_in'])) {
            $hours = (int)$data['closes_in'];
            if (!in_array($hours, [1, 6, 24, 72, 168], true)) fail(422, 'Выберите допустимый срок опроса.');
            $closesAt = stamp($hours * 3600);
        }
        $messageId = transaction(function () use ($chatId, $uid, $question, $options, $nonce, $multi, $closesAt): int {
            query('INSERT INTO messages (chat_id, user_id, body, nonce, created_at) VALUES (?, ?, ?, ?, ?)', [$chatId, $uid, message_store($question), $nonce, stamp()]);
            $messageId = (int)db()->lastInsertId();
            query('INSERT INTO chat_polls (message_id, question, multi_choice, closes_at) VALUES (?, ?, ?, ?)', [$messageId, $question, $multi, $closesAt]);
            foreach ($options as $label) query('INSERT INTO chat_poll_options (message_id, label) VALUES (?, ?)', [$messageId, $label]);
            return $messageId;
        });
        result(['id' => $messageId]);
    }
    if ($action === 'poll.vote') {
        rate('poll-vote:' . $uid, 120, 60);
        $messageId = (int)($data['message_id'] ?? 0);
        $optionIds = $data['option_ids'] ?? null;
        if ($messageId < 1 || !is_array($optionIds) || count($optionIds) < 1 || count($optionIds) > 10) fail(422, 'Выберите вариант ответа.');
        $poll = one('SELECT multi_choice, closes_at FROM chat_polls WHERE message_id = ? AND EXISTS (SELECT 1 FROM messages WHERE id = ? AND chat_id = ?)', [$messageId, $messageId, $chatId]);
        if (!$poll) fail(404, 'Опрос не найден.');
        if ($poll['closes_at'] !== null && $poll['closes_at'] <= stamp()) fail(409, 'Опрос уже закрыт.');
        $selected = array_values(array_unique(array_map('intval', $optionIds)));
        if (!$selected || (!$poll['multi_choice'] && count($selected) !== 1)) fail(422, 'Для этого опроса выберите один вариант.');
        $valid = query('SELECT id FROM chat_poll_options WHERE message_id = ? AND id IN (' . implode(',', array_fill(0, count($selected), '?')) . ')', array_merge([$messageId], $selected))->fetchAll();
        if (count($valid) !== count($selected)) fail(422, 'Вариант ответа не найден.');
        transaction(function () use ($messageId, $uid, $selected, $poll): void {
            query('DELETE FROM chat_poll_votes WHERE message_id = ? AND user_id = ?', [$messageId, $uid]);
            foreach ($selected as $optionId) query('INSERT INTO chat_poll_votes (message_id, option_id, user_id, created_at) VALUES (?, ?, ?, ?)', [$messageId, $optionId, $uid, stamp()]);
        });
        result(collaboration_poll_state($messageId, $uid));
    }
    if ($action === 'message.bookmark') {
        $messageId = (int)($data['message_id'] ?? 0);
        if ($messageId < 1 || !one('SELECT id FROM messages WHERE id = ? AND chat_id = ?', [$messageId, $chatId])) fail(404, 'Сообщение не найдено.');
        $existing = one('SELECT message_id FROM message_bookmarks WHERE user_id = ? AND message_id = ?', [$uid, $messageId]);
        if ($existing) query('DELETE FROM message_bookmarks WHERE user_id = ? AND message_id = ?', [$uid, $messageId]);
        else query('INSERT INTO message_bookmarks (user_id, message_id, created_at) VALUES (?, ?, ?)', [$uid, $messageId, stamp()]);
        result(['bookmarked' => !$existing]);
    }
    if ($action === 'chat.preferences') {
        $pinned = !empty($data['is_pinned']) ? 1 : 0;
        $folder = trim((string)($data['folder'] ?? ''));
        if (mb_strlen($folder, 'UTF-8') > 40) fail(422, 'Название папки — не более 40 символов.');
        if ($folder === '' && !$pinned) query('DELETE FROM chat_preferences WHERE user_id = ? AND chat_id = ?', [$uid, $chatId]);
        elseif (db()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') query('INSERT INTO chat_preferences (user_id, chat_id, folder, is_pinned) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE folder = VALUES(folder), is_pinned = VALUES(is_pinned)', [$uid, $chatId, $folder, $pinned]);
        else query('INSERT INTO chat_preferences (user_id, chat_id, folder, is_pinned) VALUES (?, ?, ?, ?) ON CONFLICT(user_id, chat_id) DO UPDATE SET folder = excluded.folder, is_pinned = excluded.is_pinned', [$uid, $chatId, $folder, $pinned]);
        result(['folder' => $folder, 'is_pinned' => (bool)$pinned]);
    }
    if ($action === 'scheduled.list') {
        result(['scheduled' => query('SELECT id, body, send_at, created_at FROM scheduled_messages WHERE chat_id = ? AND user_id = ? AND status = ? ORDER BY send_at LIMIT 100', [$chatId, $uid, 'pending'])->fetchAll()]);
    }
    if ($action === 'scheduled.create') {
        if ($chat['kind'] === 'channel' && $chat['role'] !== 'owner') fail(403, 'Публиковать в канале может только владелец.');
        rate('scheduled-create:' . $uid, 30, 60);
        $body = message_text($data);
        $raw = $data['send_at'] ?? '';
        if (!is_string($raw)) fail(422, 'Выберите дату отправки.');
        try { $when = new DateTimeImmutable($raw); } catch (Throwable) { fail(422, 'Некорректная дата отправки.'); }
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        if ($when <= $now->modify('+30 seconds') || $when > $now->modify('+90 days')) fail(422, 'Время отправки должно быть в пределах ближайших 90 дней.');
        $nonce = field($data, 'nonce', 16, 64);
        if (!preg_match('/^[a-zA-Z0-9_-]+$/D', $nonce)) fail(422, 'Некорректный идентификатор сообщения.');
        $whenUtc = $when->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        query('INSERT INTO scheduled_messages (chat_id, user_id, body, send_at, nonce, created_at) VALUES (?, ?, ?, ?, ?, ?)', [$chatId, $uid, message_store($body), $whenUtc, $nonce, stamp()]);
        result(['id' => (int)db()->lastInsertId(), 'send_at' => $whenUtc]);
    }
    if ($action === 'scheduled.cancel') {
        $id = (int)($data['id'] ?? 0);
        query('UPDATE scheduled_messages SET status = ? WHERE id = ? AND chat_id = ? AND user_id = ? AND status = ?', ['cancelled', $id, $chatId, $uid, 'pending']);
        result(['ok' => true]);
    }
    if ($action === 'group.restrict') {
        if ($chat['kind'] !== 'group' || $chat['role'] !== 'owner') fail(403, 'Управлять ограничениями может только владелец группы.');
        $target = (int)($data['user_id'] ?? 0);
        if ($target < 1 || $target === $uid || !one('SELECT user_id FROM members WHERE chat_id = ? AND user_id = ?', [$chatId, $target])) fail(422, 'Выберите участника группы.');
        $minutes = (int)($data['minutes'] ?? 0);
        if (!in_array($minutes, [0, 10, 60, 1440, 10080], true)) fail(422, 'Выберите срок ограничения.');
        $until = $minutes ? stamp($minutes * 60) : null;
        if ($until === null) query('DELETE FROM group_restrictions WHERE chat_id = ? AND user_id = ?', [$chatId, $target]);
        elseif (db()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') query('INSERT INTO group_restrictions (chat_id, user_id, restricted_until, created_by, created_at) VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE restricted_until = VALUES(restricted_until), created_by = VALUES(created_by), created_at = VALUES(created_at)', [$chatId, $target, $until, $uid, stamp()]);
        else query('INSERT INTO group_restrictions (chat_id, user_id, restricted_until, created_by, created_at) VALUES (?, ?, ?, ?, ?) ON CONFLICT(chat_id, user_id) DO UPDATE SET restricted_until = excluded.restricted_until, created_by = excluded.created_by, created_at = excluded.created_at', [$chatId, $target, $until, $uid, stamp()]);
        query('INSERT INTO group_moderation_log (chat_id, actor_id, target_id, action, details, created_at) VALUES (?, ?, ?, ?, ?, ?)', [$chatId, $uid, $target, $minutes ? 'restrict' : 'unrestrict', (string)$minutes, stamp()]);
        result(['restricted_until' => $until]);
    }
    if ($action === 'group.moderation-log') {
        if ($chat['kind'] !== 'group' || $chat['role'] !== 'owner') fail(403, 'Журнал доступен только владельцу группы.');
        result(['events' => query('SELECT l.id, l.actor_id, actor.username AS actor_username, l.target_id, target.username AS target_username, l.action, l.details, l.created_at FROM group_moderation_log l JOIN users actor ON actor.id = l.actor_id JOIN users target ON target.id = l.target_id WHERE l.chat_id = ? ORDER BY l.id DESC LIMIT 100', [$chatId])->fetchAll()]);
    }
    fail(404, 'Действие не найдено.');
}

function scheduled_publish_due(): void {
    $due = query("SELECT id, chat_id, user_id, body, nonce FROM scheduled_messages WHERE status = 'pending' AND send_at <= ? ORDER BY id LIMIT 20", [stamp()])->fetchAll();
    foreach ($due as $item) {
        transaction(function () use ($item): void {
            $claim = query("UPDATE scheduled_messages SET status = 'sending' WHERE id = ? AND status = 'pending'", [$item['id']]);
            if ($claim->rowCount() === 0) return;
            $membership = one('SELECT c.kind, m.role FROM chats c JOIN members m ON m.chat_id = c.id WHERE c.id = ? AND m.user_id = ?', [$item['chat_id'], $item['user_id']]);
            if (!$membership || ($membership['kind'] === 'channel' && $membership['role'] !== 'owner') || service_ban((int)$item['user_id'])) {
                query("UPDATE scheduled_messages SET status = 'cancelled' WHERE id = ?", [$item['id']]);
                return;
            }
            query('INSERT INTO messages (chat_id, user_id, body, nonce, created_at) VALUES (?, ?, ?, ?, ?)', [$item['chat_id'], $item['user_id'], $item['body'], $item['nonce'], stamp()]);
            $messageId = (int)db()->lastInsertId();
            query("UPDATE scheduled_messages SET status = 'sent', sent_message_id = ? WHERE id = ?", [$messageId, $item['id']]);
            if ((int)$item['user_id'] !== bot_creator_id()) bot_creator_process((int)$item['chat_id'], (int)$item['user_id'], $messageId, message_read($item['body']));
            if ((int)$item['user_id'] !== service_bot_id()) service_bot_process((int)$item['chat_id'], (int)$item['user_id'], $messageId, message_read($item['body']));
            bot_platform_publish_message($messageId);
        });
    }
}
