<?php
/**
 * Core Helper Functions & Notification Engine
 * Laboratory Equipment Reservation System (LERS)
 * Author: Prishan Samarasinghe (MSc IT)
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/validation.php';

/**
 * Set a session flash message.
 */
function setFlash(string $type, string $message): void
{
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    $_SESSION['flash_' . $type] = $message;
}

/**
 * Retrieve and clear flash messages.
 */
function getFlashes(): array
{
    $flashes = [];
    $types = ['success', 'error', 'warning', 'info'];

    foreach ($types as $type) {
        $key = 'flash_' . $type;
        if (!empty($_SESSION[$key])) {
            $flashes[$type] = $_SESSION[$key];
            unset($_SESSION[$key]);
        }
    }

    return $flashes;
}

/**
 * Render flash messages as styled HTML banners.
 */
function renderFlashes(): string
{
    $flashes = getFlashes();
    if (empty($flashes)) {
        return '';
    }

    $html = '<div class="flash-messages-container" style="margin-bottom: 1.5rem;">';
    foreach ($flashes as $type => $message) {
        $colorClass = 'alert-' . $type;
        $icon = match($type) {
            'success' => '✓',
            'error'   => '✕',
            'warning' => '⚠',
            default   => 'ℹ'
        };
        $html .= sprintf(
            '<div class="alert %s" role="alert"><span class="alert-icon">%s</span> <span>%s</span></div>',
            htmlspecialchars($colorClass, ENT_QUOTES, 'UTF-8'),
            $icon,
            htmlspecialchars($message, ENT_QUOTES, 'UTF-8')
        );
    }
    $html .= '</div>';
    return $html;
}

/**
 * Create an in-app notification entry for a user.
 */
function createNotification(int $userId, string $title, string $message, string $type = 'system'): bool
{
    $pdo = getDBConnection();
    $stmt = $pdo->prepare("
        INSERT INTO notifications (user_id, title, message, type, is_read, created_at)
        VALUES (?, ?, ?, ?, 0, NOW())
    ");
    return $stmt->execute([$userId, $title, $message, $type]);
}

/**
 * Get count of unread notifications for a user.
 */
function getUnreadNotificationCount(int $userId): int
{
    $pdo = getDBConnection();
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0");
    $stmt->execute([$userId]);
    return (int)$stmt->fetchColumn();
}

/**
 * Get recent notifications for a user.
 */
function getRecentNotifications(int $userId, int $limit = 5): array
{
    $pdo = getDBConnection();
    $stmt = $pdo->prepare("
        SELECT notification_id, title, message, type, is_read, created_at
        FROM notifications
        WHERE user_id = ?
        ORDER BY created_at DESC
        LIMIT ?
    ");
    $stmt->bindValue(1, $userId, PDO::PARAM_INT);
    $stmt->bindValue(2, $limit, PDO::PARAM_INT);
    $stmt->execute();
    return $stmt->fetchAll();
}

/**
 * Format datetime for academic interface.
 */
function formatDateTime(?string $datetime): string
{
    if (!$datetime) return 'N/A';
    return date('M d, Y - h:i A', strtotime($datetime));
}

function formatDate(?string $datetime): string
{
    if (!$datetime) return 'N/A';
    return date('M d, Y', strtotime($datetime));
}

function formatTime(?string $datetime): string
{
    if (!$datetime) return 'N/A';
    return date('h:i A', strtotime($datetime));
}

/**
 * Render visual status badge HTML.
 */
function renderStatusBadge(string $status): string
{
    $normalized = strtolower(trim($status));
    $label = ucwords(str_replace('_', ' ', $normalized));

    $badgeClass = match($normalized) {
        'operational', 'confirmed', 'completed' => 'badge-success',
        'pending'                               => 'badge-warning',
        'maintenance', 'rejected', 'cancelled'  => 'badge-danger',
        'checked_out'                           => 'badge-info',
        'decommissioned'                        => 'badge-dark',
        default                                 => 'badge-secondary'
    };

    return sprintf(
        '<span class="badge %s">%s</span>',
        htmlspecialchars($badgeClass, ENT_QUOTES, 'UTF-8'),
        htmlspecialchars($label, ENT_QUOTES, 'UTF-8')
    );
}

/**
 * Human-readable role label.
 */
function getRoleLabel(string $role): string
{
    return match($role) {
        'admin'      => 'System Administrator',
        'supervisor' => 'Lab Supervisor / Tech',
        'student'    => 'Student / Researcher',
        default      => ucfirst($role)
    };
}

/**
 * Server-side collision detection for reservations.
 * Enforces NFR-1 using composite indexes on (equipment_id, start_time, end_time, status).
 *
 * Overlap condition:
 * (ExistingStart < NewEnd) AND (ExistingEnd > NewStart)
 */
function detectReservationCollision(PDO $pdo, int $equipmentId, string $startDateTime, string $endDateTime, ?int $excludeReservationId = null): bool
{
    $sql = "
        SELECT COUNT(*)
        FROM reservations
        WHERE equipment_id = :equipment_id
          AND status IN ('pending', 'confirmed', 'checked_out')
          AND (start_time < :end_time AND end_time > :start_time)
    ";

    $params = [
        ':equipment_id' => $equipmentId,
        ':start_time'   => $startDateTime,
        ':end_time'     => $endDateTime
    ];

    if ($excludeReservationId !== null) {
        $sql .= " AND reservation_id != :exclude_id";
        $params[':exclude_id'] = $excludeReservationId;
    }

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    return (int)$stmt->fetchColumn() > 0;
}

/**
 * Check if the requested window intersects a scheduled maintenance blackout.
 */
function detectMaintenanceCollision(PDO $pdo, int $equipmentId, string $startDateTime, string $endDateTime): ?array
{
    $stmt = $pdo->prepare("
        SELECT log_id, start_datetime, end_datetime, maintenance_type, servicing_notes
        FROM maintenance_logs
        WHERE equipment_id = :equipment_id
          AND (start_datetime < :end_time AND end_datetime > :start_time)
        LIMIT 1
    ");
    $stmt->execute([
        ':equipment_id' => $equipmentId,
        ':start_time'   => $startDateTime,
        ':end_time'     => $endDateTime
    ]);

    $result = $stmt->fetch();
    return $result ?: null;
}

/* ==========================================================================
   Fixed 4-Hour Time Slot Engine
   A day is divided into SLOTS_PER_DAY consecutive blocks of SLOT_HOURS,
   beginning at SLOT_DAY_START_HOUR (default: 6 slots covering 00:00-24:00).
   ========================================================================== */

const SLOT_HOURS          = 4;
const SLOT_DAY_START_HOUR = 0;
const SLOTS_PER_DAY       = 6;

/**
 * Build the list of fixed slots for a given date (Y-m-d).
 *
 * @return array<int, array{index:int, start:string, end:string, label:string}>
 */
function getDailySlots(string $date): array
{
    $slots = [];
    $dayBase = new DateTimeImmutable($date . ' 00:00:00');

    for ($i = 0; $i < SLOTS_PER_DAY; $i++) {
        $startHour = SLOT_DAY_START_HOUR + ($i * SLOT_HOURS);
        $start = $dayBase->modify('+' . $startHour . ' hours');
        $end   = $start->modify('+' . SLOT_HOURS . ' hours');

        $slots[$i] = [
            'index' => $i,
            'start' => $start->format('Y-m-d H:i:s'),
            'end'   => $end->format('Y-m-d H:i:s'),
            'label' => $start->format('H:i') . ' – ' . ($end->format('H:i') === '00:00' ? '24:00' : $end->format('H:i')),
        ];
    }

    return $slots;
}

/**
 * Resolve a slot by date and index. Returns null for an invalid index/date.
 */
function getSlotByIndex(string $date, int $index): ?array
{
    if (!isValidIsoCalendarDate($date) || $index < 0 || $index >= SLOTS_PER_DAY) {
        return null;
    }
    return getDailySlots($date)[$index] ?? null;
}

/**
 * Return the slot window that immediately follows the given end datetime
 * (aligned to the slot grid), used for booking renewal.
 *
 * @return array{start:string, end:string, label:string}
 */
function getNextSlotWindow(string $endDateTime): array
{
    $endTs = strtotime($endDateTime);
    $date  = date('Y-m-d', $endTs);

    foreach ([$date, date('Y-m-d', strtotime($date . ' +1 day'))] as $d) {
        foreach (getDailySlots($d) as $slot) {
            if (strtotime($slot['start']) >= $endTs) {
                return [
                    'start' => $slot['start'],
                    'end'   => $slot['end'],
                    'label' => date('M d', strtotime($slot['start'])) . ', ' . $slot['label'],
                ];
            }
        }
    }

    // Fallback (should not be reached with a full-day slot grid)
    $start = date('Y-m-d H:i:s', $endTs);
    $end   = date('Y-m-d H:i:s', $endTs + SLOT_HOURS * 3600);
    return ['start' => $start, 'end' => $end, 'label' => formatDateTime($start)];
}

/**
 * Determine availability of a time window for a piece of equipment.
 *
 * @return string 'free' | 'booked' | 'maintenance'
 */
function getWindowAvailability(PDO $pdo, int $equipmentId, string $start, string $end, ?int $excludeReservationId = null): string
{
    if (detectMaintenanceCollision($pdo, $equipmentId, $start, $end)) {
        return 'maintenance';
    }
    if (detectReservationCollision($pdo, $equipmentId, $start, $end, $excludeReservationId)) {
        return 'booked';
    }
    return 'free';
}
