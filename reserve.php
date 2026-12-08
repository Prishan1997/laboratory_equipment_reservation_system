<?php
/**
 * Screen 03: Reservation Request & Fixed 4-Hour Slot Picker View
 * Laboratory Equipment Reservation System (LERS)
 * Author: Prishan Samarasinghe (MSc IT)
 *
 * Modes:
 *   - New booking:    reserve.php?id={equipment_id}[&date=Y-m-d]
 *   - Update booking: reserve.php?edit={reservation_id}[&date=Y-m-d]
 */

declare(strict_types=1);

$pageTitle = 'Booking Engine';
require_once __DIR__ . '/includes/header.php';
requireLogin();

$pdo = getDBConnection();
$currentUser = getCurrentUser();
$userId = (int)$currentUser['user_id'];

// --------------------------------------------------------------------------
// Resolve mode: new reservation vs. update of an existing reservation
// --------------------------------------------------------------------------
$editId  = (int)($_GET['edit'] ?? 0);
$isEdit  = $editId > 0;
$editing = null;

if ($isEdit) {
    $stmt = $pdo->prepare("SELECT * FROM reservations WHERE reservation_id = ? AND user_id = ?");
    $stmt->execute([$editId, $userId]);
    $editing = $stmt->fetch();

    if (!$editing) {
        setFlash('error', 'Reservation not found or you do not have permission to update it.');
        header('Location: my_bookings.php');
        exit;
    }
    if (!in_array($editing['status'], ['pending', 'confirmed'], true)) {
        setFlash('warning', 'Only Pending or Confirmed reservations can be updated.');
        header('Location: my_bookings.php');
        exit;
    }
    if (strtotime($editing['start_time']) <= time()) {
        setFlash('warning', 'Reservation #' . $editId . ' has already started and can no longer be updated.');
        header('Location: my_bookings.php');
        exit;
    }
    $equipmentId = (int)$editing['equipment_id'];
} else {
    $equipmentId = (int)($_GET['id'] ?? 0);
}

if ($equipmentId <= 0) {
    setFlash('error', 'Invalid equipment selected.');
    header('Location: catalog.php');
    exit;
}

// Fetch equipment record
$stmt = $pdo->prepare("SELECT * FROM equipment WHERE equipment_id = ?");
$stmt->execute([$equipmentId]);
$equipment = $stmt->fetch();

if (!$equipment) {
    setFlash('error', 'The requested apparatus does not exist.');
    header('Location: catalog.php');
    exit;
}

if ($equipment['status'] === 'decommissioned') {
    setFlash('error', 'This equipment has been permanently decommissioned.');
    header('Location: catalog.php');
    exit;
}

$baseUrl = $isEdit ? 'reserve.php?edit=' . $editId : 'reserve.php?id=' . $equipmentId;

// --------------------------------------------------------------------------
// Selected date (defaults to today, or the reservation date in update mode)
// --------------------------------------------------------------------------
$today       = date('Y-m-d');
$defaultDate = $isEdit ? date('Y-m-d', strtotime($editing['start_time'])) : $today;

$selectedDate = trim((string)($_GET['date'] ?? $defaultDate));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $selectedDate) || !strtotime($selectedDate)) {
    $selectedDate = $defaultDate;
}
if ($selectedDate < $today) {
    $selectedDate = $today;
}

$prevDate = date('Y-m-d', strtotime($selectedDate . ' -1 day'));
$nextDate = date('Y-m-d', strtotime($selectedDate . ' +1 day'));

// --------------------------------------------------------------------------
// Handle Form Submission (create or update)
// --------------------------------------------------------------------------
$errorMessage = '';
$postedIndex  = null;
$purposeValue = $isEdit
    ? (string)$editing['purpose']
    : 'Gold-nanoparticle thin film substrate characterization for MSc thesis chapter 4.';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf_token'] ?? '';
    if (!validateCSRFToken($token)) {
        $errorMessage = 'Security Token Error. Please resubmit the reservation.';
    } else {
        $slotDate     = trim((string)($_POST['slot_date'] ?? ''));
        $hasSlot      = isset($_POST['slot_index']) && $_POST['slot_index'] !== '';
        $postedIndex  = $hasSlot ? (int)$_POST['slot_index'] : null;
        $purpose      = trim((string)($_POST['purpose'] ?? ''));
        $purposeValue = $purpose;

        $slot = $hasSlot ? getSlotByIndex($slotDate, (int)$postedIndex) : null;

        if (!$slot) {
            $errorMessage = 'Please select one of the available 4-hour time slots.';
        } elseif ($purpose === '') {
            $errorMessage = 'Research Purpose / Thesis Description is mandatory.';
        } elseif (strtotime($slot['start']) <= time()) {
            $errorMessage = 'The selected time slot has already started or passed. Please choose a future slot.';
        } elseif ($equipment['status'] === 'maintenance') {
            $errorMessage = 'Cannot reserve: Equipment is declared under active maintenance.';
        } else {
            $startFormatted = $slot['start'];
            $endFormatted   = $slot['end'];

            // Transactional Collision Check (InnoDB ACID compliance)
            $pdo->beginTransaction();

            try {
                // Serialize concurrent bookings on the same apparatus
                $lock = $pdo->prepare("SELECT equipment_id FROM equipment WHERE equipment_id = ? FOR UPDATE");
                $lock->execute([$equipmentId]);

                $availability = getWindowAvailability(
                    $pdo,
                    $equipmentId,
                    $startFormatted,
                    $endFormatted,
                    $isEdit ? $editId : null
                );

                if ($availability === 'booked') {
                    $pdo->rollBack();
                    $errorMessage = 'Booking Collision Detected: The ' . $slot['label'] . ' slot is already reserved. Please choose another slot.';
                } elseif ($availability === 'maintenance') {
                    $pdo->rollBack();
                    $errorMessage = 'Maintenance Conflict: The ' . $slot['label'] . ' slot intersects a scheduled calibration/repair blackout.';
                } elseif ($isEdit) {
                    // ---------------- UPDATE EXISTING RESERVATION ----------------
                    $slotChanged = ($startFormatted !== $editing['start_time'] || $endFormatted !== $editing['end_time']);
                    $newStatus   = $editing['status'];
                    $reviewedBy  = $editing['reviewed_by'];

                    if ($slotChanged) {
                        // A new time window must be re-approved where approval is required
                        $newStatus  = ($equipment['requires_approval'] == 1) ? 'pending' : 'confirmed';
                        $reviewedBy = ($equipment['requires_approval'] == 1) ? null : $reviewedBy;
                    }

                    $upd = $pdo->prepare("
                        UPDATE reservations
                        SET start_time = ?, end_time = ?, purpose = ?, status = ?, reviewed_by = ?
                        WHERE reservation_id = ? AND user_id = ?
                    ");
                    $upd->execute([
                        $startFormatted,
                        $endFormatted,
                        $purpose,
                        $newStatus,
                        $reviewedBy,
                        $editId,
                        $userId
                    ]);

                    $pdo->commit();

                    $notifMsg = sprintf(
                        'Your reservation #%d for %s has been updated to %s – %s. Current status: %s.',
                        $editId,
                        $equipment['equipment_name'],
                        formatDateTime($startFormatted),
                        formatTime($endFormatted),
                        strtoupper($newStatus)
                    );
                    createNotification($userId, 'Reservation Updated', $notifMsg, 'system');

                    setFlash('success', 'Reservation #' . $editId . ' successfully updated.'
                        . (($slotChanged && $newStatus === 'pending') ? ' It has been re-submitted for supervisor approval.' : ''));
                    header('Location: my_bookings.php');
                    exit;
                } else {
                    // ---------------- CREATE NEW RESERVATION ----------------
                    $initialStatus = ($equipment['requires_approval'] == 1) ? 'pending' : 'confirmed';

                    $insertRes = $pdo->prepare("
                        INSERT INTO reservations (
                            equipment_id, user_id, start_time, end_time, purpose, cert_verified, status, created_at
                        ) VALUES (?, ?, ?, ?, ?, 1, ?, NOW())
                    ");
                    $insertRes->execute([
                        $equipmentId,
                        $userId,
                        $startFormatted,
                        $endFormatted,
                        $purpose,
                        $initialStatus
                    ]);

                    $reservationId = (int)$pdo->lastInsertId();

                    // Commit transaction
                    $pdo->commit();

                    // Create In-App Notification
                    $notifMsg = sprintf(
                        'Your reservation #%d for %s from %s to %s has been registered with status: %s.',
                        $reservationId,
                        $equipment['equipment_name'],
                        formatDateTime($startFormatted),
                        formatTime($endFormatted),
                        strtoupper($initialStatus)
                    );
                    createNotification($userId, 'Reservation Submitted', $notifMsg, 'system');

                    setFlash('success', 'Reservation request #' . $reservationId . ' successfully submitted!');
                    header('Location: my_bookings.php');
                    exit;
                }
            } catch (Exception $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $errorMessage = 'System Exception: ' . $e->getMessage();
            }
        }
    }
}

// --------------------------------------------------------------------------
// Build the fixed 4-hour slot availability for the selected date
// --------------------------------------------------------------------------
$slots    = getDailySlots($selectedDate);
$dayStart = $slots[0]['start'];
$dayEnd   = $slots[count($slots) - 1]['end'];

$resStmt = $pdo->prepare("
    SELECT reservation_id, user_id, start_time, end_time, status
    FROM reservations
    WHERE equipment_id = ?
      AND status IN ('pending', 'confirmed', 'checked_out')
      AND (start_time < ? AND end_time > ?)
");
$resStmt->execute([$equipmentId, $dayEnd, $dayStart]);
$existingBookings = $resStmt->fetchAll();

$maintStmt = $pdo->prepare("
    SELECT log_id, start_datetime, end_datetime, maintenance_type
    FROM maintenance_logs
    WHERE equipment_id = ?
      AND (start_datetime < ? AND end_datetime > ?)
");
$maintStmt->execute([$equipmentId, $dayEnd, $dayStart]);
$existingMaints = $maintStmt->fetchAll();

$now = time();
$selectableCount = 0;

foreach ($slots as $i => $slot) {
    $sTs = strtotime($slot['start']);
    $eTs = strtotime($slot['end']);

    $isMaint = false;
    foreach ($existingMaints as $m) {
        if ($sTs < strtotime($m['end_datetime']) && $eTs > strtotime($m['start_datetime'])) {
            $isMaint = true;
            break;
        }
    }

    $isBooked = false;
    $isMine   = false;
    $isCurrent = false;
    foreach ($existingBookings as $b) {
        if ($sTs < strtotime($b['end_time']) && $eTs > strtotime($b['start_time'])) {
            if ($isEdit && (int)$b['reservation_id'] === $editId) {
                $isCurrent = true;   // the booking being updated does not block itself
                continue;
            }
            $isBooked = true;
            $isMine   = ((int)$b['user_id'] === $userId);
            break;
        }
    }

    if ($isMaint) {
        $state = 'maintenance';
        $statusText = 'Maintenance';
    } elseif ($isBooked) {
        $state = 'booked';
        $statusText = $isMine ? 'Your Booking' : 'Booked';
    } elseif ($sTs <= $now) {
        $state = 'past';
        $statusText = 'Unavailable';
    } elseif ($isCurrent) {
        $state = 'current';
        $statusText = 'Current Slot';
    } else {
        $state = 'free';
        $statusText = 'Available';
    }

    $slots[$i]['state']      = $state;
    $slots[$i]['statusText'] = $statusText;
    $slots[$i]['selectable'] = in_array($state, ['free', 'current'], true);

    if ($slots[$i]['selectable']) {
        $selectableCount++;
    }
}

// Pre-select: previously posted slot (on validation error) or current slot (update mode)
$preselectIndex = null;
if ($postedIndex !== null && ($_POST['slot_date'] ?? '') === $selectedDate
    && isset($slots[$postedIndex]) && $slots[$postedIndex]['selectable']) {
    $preselectIndex = $postedIndex;
} elseif ($isEdit && $postedIndex === null) {
    foreach ($slots as $i => $slot) {
        if ($slot['start'] === $editing['start_time'] && $slot['end'] === $editing['end_time'] && $slot['selectable']) {
            $preselectIndex = $i;
            break;
        }
    }
}
?>

<div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:1.25rem;">
    <div>
        <span style="font-size:0.85rem; color:#2563eb; font-weight:700; text-transform:uppercase;">
            🔬 LERS • <?= $isEdit ? 'UPDATE RESERVATION #' . $editId : 'BOOKING ENGINE' ?>
        </span>
        <h1 style="font-size:1.6rem; margin-top:0.2rem;">
            <?= sanitize($equipment['equipment_name']) ?> 
            <span style="font-size:1rem; font-weight:400; color:var(--text-muted);">(<?= sanitize($equipment['lab_location']) ?>)</span>
        </h1>
    </div>
    <div>
        <?php if ($isEdit): ?>
            <a href="my_bookings.php" class="btn btn-secondary btn-sm">&larr; Back to My Bookings</a>
        <?php else: ?>
            <a href="catalog.php" class="btn btn-secondary btn-sm">&larr; Back to Catalog</a>
        <?php endif; ?>
    </div>
</div>

<?php if (!empty($errorMessage)): ?>
    <div class="alert alert-error" style="margin-bottom: 1.5rem;">
        <span class="alert-icon">✕</span>
        <span><?= sanitize($errorMessage) ?></span>
    </div>
<?php endif; ?>

<?php if ($isEdit): ?>
    <div class="alert alert-info" style="margin-bottom: 1.5rem;">
        <span class="alert-icon">ℹ</span>
        <span>
            You are updating reservation <strong>#<?= $editId ?></strong>, currently scheduled for
            <strong><?= formatDate($editing['start_time']) ?>, <?= formatTime($editing['start_time']) ?> – <?= formatTime($editing['end_time']) ?></strong>.
            <?php if ($equipment['requires_approval'] == 1): ?>
                Changing the time slot will re-submit the booking for supervisor approval.
            <?php endif; ?>
        </span>
    </div>
<?php endif; ?>

<?php if ($equipment['status'] === 'maintenance'): ?>
    <div class="alert alert-warning" style="margin-bottom: 1.5rem;">
        <span class="alert-icon">⚠</span>
        <span>This equipment is currently under active maintenance<?= !empty($equipment['maintenance_note']) ? ' (' . sanitize($equipment['maintenance_note']) . ')' : '' ?>. Reservations cannot be placed until it is operational.</span>
    </div>
<?php endif; ?>

<!-- Section 1: Date Selection (Screen 03) -->
<section class="availability-grid-container">
    <div class="grid-date-header" style="margin-bottom:0; padding-bottom:0; border-bottom:none;">
        <h2 style="font-size: 1.15rem; color: var(--primary-navy);">
            1. SELECT RESERVATION DATE
        </h2>
        <div style="display: flex; align-items: center; gap: 0.75rem;">
            <?php if ($prevDate >= $today): ?>
                <a href="<?= $baseUrl ?>&date=<?= $prevDate ?>" class="btn btn-secondary btn-sm">&laquo; Prev</a>
            <?php else: ?>
                <span class="btn btn-secondary btn-sm" style="opacity:0.5; cursor:not-allowed;">&laquo; Prev</span>
            <?php endif; ?>
            <input 
                type="date" 
                value="<?= $selectedDate ?>" 
                min="<?= $today ?>"
                class="form-control" 
                style="width: 160px; padding: 0.35rem 0.5rem; font-size: 0.9rem;"
                onchange="if (this.value) window.location.href='<?= $baseUrl ?>&date=' + this.value;"
            >
            <a href="<?= $baseUrl ?>&date=<?= $nextDate ?>" class="btn btn-secondary btn-sm">Next &raquo;</a>
        </div>
    </div>
</section>

<!-- Section 2: Time Window & Research Justification (Screen 03) -->
<section class="card">
    <div class="card-header">
        <h2 class="card-title">2. TIME WINDOW &amp; RESEARCH JUSTIFICATION</h2>
        <span id="slot_summary" style="font-size:0.85rem; font-weight:700; color:#15803d;">
            <?= date('l, M d, Y', strtotime($selectedDate)) ?> &bull; Fixed <?= SLOT_HOURS ?>-hour slots
        </span>
    </div>
    <div class="card-body">
        <form action="<?= $baseUrl ?>&date=<?= $selectedDate ?>" method="POST" id="reservation_form">
            <?= csrfField() ?>
            <input type="hidden" name="slot_date" value="<?= $selectedDate ?>">

            <div class="form-group">
                <label class="form-label">Select a <?= SLOT_HOURS ?>-Hour Time Slot: *</label>

                <div class="slot-grid slot-grid-fixed">
                    <?php foreach ($slots as $i => $slot): ?>
                        <label class="slot-option <?= $slot['state'] ?>" title="<?= sanitize($slot['label'] . ' • ' . $slot['statusText']) ?>">
                            <input 
                                type="radio" 
                                name="slot_index" 
                                value="<?= $i ?>"
                                data-label="<?= sanitize($slot['label']) ?>"
                                <?= $slot['selectable'] ? 'required' : 'disabled' ?>
                                <?= ($preselectIndex === $i) ? 'checked' : '' ?>
                            >
                            <span class="slot-card">
                                <span class="slot-time"><?= sanitize($slot['label']) ?></span>
                                <span class="slot-status"><?= sanitize($slot['statusText']) ?></span>
                            </span>
                        </label>
                    <?php endforeach; ?>
                </div>

                <div style="display: flex; flex-wrap: wrap; gap: 1.25rem; margin-top: 0.85rem; font-size: 0.8rem; color: var(--text-muted);">
                    <span style="display:flex;align-items:center;gap:0.35rem;"><span style="width:12px;height:12px;background:#86efac;border-radius:2px;display:inline-block;"></span> Available</span>
                    <span style="display:flex;align-items:center;gap:0.35rem;"><span style="width:12px;height:12px;background:#93c5fd;border-radius:2px;display:inline-block;"></span> Selected</span>
                    <?php if ($isEdit): ?>
                        <span style="display:flex;align-items:center;gap:0.35rem;"><span style="width:12px;height:12px;background:#fde68a;border-radius:2px;display:inline-block;"></span> Current Slot</span>
                    <?php endif; ?>
                    <span style="display:flex;align-items:center;gap:0.35rem;"><span style="width:12px;height:12px;background:#cbd5e1;border-radius:2px;display:inline-block;"></span> Booked / Past</span>
                    <span style="display:flex;align-items:center;gap:0.35rem;"><span style="width:12px;height:12px;background:#fca5a5;border-radius:2px;display:inline-block;"></span> Scheduled Maintenance</span>
                </div>

                <?php if ($selectableCount === 0): ?>
                    <p style="margin-top:0.75rem; font-size:0.85rem; color:#b45309; font-weight:600;">
                        No slots are available on this date. Please use Next &raquo; to choose another day.
                    </p>
                <?php endif; ?>
            </div>

            <div class="form-group">
                <label for="purpose" class="form-label">Research Purpose / Thesis Description: *</label>
                <textarea 
                    id="purpose" 
                    name="purpose" 
                    rows="3" 
                    class="form-control" 
                    placeholder="Provide research justification, sample composition, and grant/thesis chapter mapping..." 
                    required
                ><?= sanitize($purposeValue) ?></textarea>
            </div>

            <div style="display: flex; justify-content: flex-end; gap: 0.75rem; margin-top: 1.25rem;">
                <a href="<?= $isEdit ? 'my_bookings.php' : 'catalog.php' ?>" class="btn btn-secondary">Cancel</a>
                <button 
                    type="submit" 
                    class="btn btn-primary"
                    <?= ($selectableCount === 0 || $equipment['status'] === 'maintenance') ? 'disabled' : '' ?>
                >
                    <span><?= $isEdit ? 'Update Reservation' : 'Submit Reservation' ?></span>
                </button>
            </div>
        </form>
    </div>
</section>

<script>
(function () {
    var summary = document.getElementById('slot_summary');
    var dateLabel = <?= json_encode(date('l, M d, Y', strtotime($selectedDate))) ?>;
    function refresh() {
        var checked = document.querySelector('input[name="slot_index"]:checked');
        if (checked) {
            summary.textContent = 'Selected: ' + dateLabel + ' • ' + checked.getAttribute('data-label') + ' (<?= SLOT_HOURS ?>.0h)';
            summary.style.color = '#1d4ed8';
        }
    }
    document.querySelectorAll('input[name="slot_index"]').forEach(function (el) {
        el.addEventListener('change', refresh);
    });
    refresh();
})();
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
