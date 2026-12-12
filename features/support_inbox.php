<?php
/**
 * Kotak masuk balasan Superadmin untuk tiket SIMAD.
 *
 * Menyinkronkan daftar tiket dari Superadmin, lalu membuat notifikasi lokal
 * saat jumlah balasan admin bertambah. Tidak menyimpan kredensial apa pun.
 */

require_once __DIR__ . '/support_client.php';

if (!function_exists('simad_support_inbox_ensure')) {
    function simad_support_inbox_ensure(PDO $pdo): void
    {
        static $done = false;
        if ($done) return;
        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS tb_support_inbox (
                ticket_id INT UNSIGNED NOT NULL PRIMARY KEY,
                ticket_number VARCHAR(40) NULL,
                subject VARCHAR(191) NULL,
                status VARCHAR(30) NULL,
                admin_reply_count INT NOT NULL DEFAULT 0,
                notified_count INT NOT NULL DEFAULT 0,
                last_reply_at DATETIME NULL,
                last_synced_at DATETIME NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            $done = true;
        } catch (Throwable $e) {
            error_log('Support inbox schema error: ' . $e->getMessage());
        }
    }
}

if (!function_exists('simad_support_inbox_sync')) {
    /**
     * Sinkronkan status tiket + buat notifikasi untuk balasan baru.
     * Throttle 5 menit per sesi kecuali $force.
     *
     * @return array{ok:bool,skipped?:bool,notified?:int,error?:string}
     */
    function simad_support_inbox_sync(PDO $pdo, bool $force = false): array
    {
        $now = time();
        $last = (int) ($_SESSION['support_inbox_sync_at'] ?? 0);
        if (!$force && $now - $last < 300) {
            return ['ok' => true, 'skipped' => true];
        }
        $_SESSION['support_inbox_sync_at'] = $now;

        if (!function_exists('simad_feature_credentials_configured') || !simad_feature_credentials_configured()) {
            return ['ok' => false, 'error' => 'credentials_missing'];
        }

        $res = simad_support_request('GET', 'tickets');
        if (empty($res['ok'])) {
            return ['ok' => false, 'error' => (string) ($res['error'] ?? 'sync_failed')];
        }

        simad_support_inbox_ensure($pdo);
        $tickets = is_array($res['data']['tickets'] ?? null) ? $res['data']['tickets'] : [];
        $notified = 0;

        foreach ($tickets as $ticket) {
            $ticketId = (int) ($ticket['id'] ?? 0);
            if ($ticketId <= 0) continue;

            $replyCount = (int) ($ticket['admin_reply_count'] ?? 0);
            $lastReplyAt = !empty($ticket['last_reply_at']) ? (string) $ticket['last_reply_at'] : null;

            try {
                $stmt = $pdo->prepare('SELECT notified_count FROM tb_support_inbox WHERE ticket_id = ? LIMIT 1');
                $stmt->execute([$ticketId]);
                $seen = $stmt->fetchColumn();
                $seen = $seen === false ? null : (int) $seen;
            } catch (Throwable $e) {
                $seen = null;
            }

            $isNewReply = $replyCount > 0 && ($seen === null ? $replyCount > 0 : $replyCount > $seen);

            if ($isNewReply) {
                $snippet = '';
                try {
                    $thread = simad_support_request('GET', 'tickets/' . $ticketId);
                    $messages = is_array($thread['data']['messages'] ?? null) ? $thread['data']['messages'] : [];
                    foreach (array_reverse($messages) as $msg) {
                        if (strtolower((string) ($msg['sender_type'] ?? '')) === 'admin') {
                            $snippet = trim(preg_replace('/\s+/', ' ', (string) ($msg['message'] ?? '')));
                            break;
                        }
                    }
                } catch (Throwable $e) {
                    $snippet = '';
                }

                $subject = trim((string) ($ticket['subject'] ?? ''));
                $message = 'Balasan baru dari Superadmin untuk ' . (string) ($ticket['ticket_number'] ?? ('tiket #' . $ticketId))
                    . ($subject !== '' ? ' · ' . mb_strimwidth($subject, 0, 60, '…') : '')
                    . ($snippet !== '' ? ': ' . mb_strimwidth($snippet, 0, 90, '…') : '');

                if (function_exists('createNotification')) {
                    createNotification($pdo, $message, 'bantuan.php?ticket_id=' . $ticketId, 'info', 'system:superadmin', 'admin_kepala_tu');
                    $notified++;
                }
            }

            try {
                $up = $pdo->prepare('INSERT INTO tb_support_inbox
                    (ticket_id, ticket_number, subject, status, admin_reply_count, notified_count, last_reply_at, last_synced_at)
                    VALUES (?, ?, ?, ?, ?, ?, ?, NOW())
                    ON DUPLICATE KEY UPDATE
                        ticket_number = VALUES(ticket_number),
                        subject = VALUES(subject),
                        status = VALUES(status),
                        admin_reply_count = VALUES(admin_reply_count),
                        notified_count = GREATEST(notified_count, VALUES(notified_count)),
                        last_reply_at = VALUES(last_reply_at),
                        last_synced_at = NOW()');
                $up->execute([
                    $ticketId,
                    (string) ($ticket['ticket_number'] ?? ''),
                    (string) ($ticket['subject'] ?? ''),
                    (string) ($ticket['status'] ?? ''),
                    $replyCount,
                    $replyCount,
                    $lastReplyAt,
                ]);
            } catch (Throwable $e) {
                error_log('Support inbox upsert error: ' . $e->getMessage());
            }
        }

        return ['ok' => true, 'notified' => $notified, 'tickets' => count($tickets)];
    }
}

if (!function_exists('simad_support_inbox_notifications')) {
    /**
     * Notifikasi lokal terkait balasan tiket.
     *
     * @return array<int,array<string,mixed>>
     */
    function simad_support_inbox_notifications(PDO $pdo, bool $unreadOnly = false): array
    {
        if (!function_exists('getNotifications')) {
            return [];
        }
        $rows = [];
        foreach ((array) getNotifications($pdo) as $n) {
            if (!str_contains((string) ($n['link'] ?? ''), 'bantuan.php')) continue;
            if ($unreadOnly && !empty($n['is_read'])) continue;
            $rows[] = $n;
        }
        return $rows;
    }
}

if (!function_exists('simad_support_inbox_unread_count')) {
    function simad_support_inbox_unread_count(PDO $pdo): int
    {
        return count(simad_support_inbox_notifications($pdo, true));
    }
}

if (!function_exists('simad_support_inbox_unread_ticket_ids')) {
    /**
     * @return array<int,bool> ticket_id => true untuk tiket dengan balasan belum dibaca
     */
    function simad_support_inbox_unread_ticket_ids(PDO $pdo): array
    {
        $ids = [];
        foreach (simad_support_inbox_notifications($pdo, true) as $n) {
            if (preg_match('/[?&]ticket_id=(\d+)/', (string) ($n['link'] ?? ''), $m)) {
                $ids[(int) $m[1]] = true;
            }
        }
        return $ids;
    }
}

if (!function_exists('simad_support_inbox_mark_read')) {
    /**
     * Tandai notifikasi balasan sudah dibaca (semua atau satu tiket).
     */
    function simad_support_inbox_mark_read(PDO $pdo, ?int $ticketId = null): int
    {
        if (!function_exists('markNotificationAsRead')) {
            return 0;
        }
        $marked = 0;
        foreach (simad_support_inbox_notifications($pdo, true) as $n) {
            if ($ticketId !== null) {
                $link = (string) ($n['link'] ?? '');
                if (!str_contains($link, 'ticket_id=' . $ticketId)) continue;
            }
            if (markNotificationAsRead($pdo, (int) $n['id'])) {
                $marked++;
            }
        }
        return $marked;
    }
}
