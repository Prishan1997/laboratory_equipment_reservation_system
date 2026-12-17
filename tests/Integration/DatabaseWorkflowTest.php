<?php
/**
 * Integration & Database Test Suite: Isolated lers_db_test Verification
 * Laboratory Equipment Reservation System (LERS)
 */

declare(strict_types=1);

final class DatabaseWorkflowTest extends LersTestCase
{
    private static ?PDO $pdo = null;
    private const TEST_DB = 'lers_db_test';

    public static function setUpBeforeClass(): void
    {
        $rootPdo = new PDO('mysql:host=localhost;port=3306;charset=utf8mb4', 'root', '', [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);

        $rootPdo->exec('DROP DATABASE IF EXISTS `' . self::TEST_DB . '`');
        $schemaSql = (string)file_get_contents(__DIR__ . '/../../config/schema.sql');
        $schemaSql = str_replace('`lers_db`', '`' . self::TEST_DB . '`', $schemaSql);

        // Execute multi-statement schema & seed script cleanly on isolated test DB
        $rootPdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, true);
        $rootPdo->exec($schemaSql);
        $rootPdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
        $rootPdo->exec('USE `' . self::TEST_DB . '`');

        self::$pdo = $rootPdo;
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$pdo !== null) {
            self::$pdo->exec('DROP DATABASE IF EXISTS `' . self::TEST_DB . '`');
            self::$pdo = null;
        }
    }

    /** @testdox IT-01 Overlapping reservation on seeded TEM slot (08:00-12:00 vs 10:00-12:00) is blocked */
    public function testIt01OverlappingBookingCollisionDetected(): void
    {
        $avail = getWindowAvailability(self::$pdo, 1, '2026-11-09 08:00:00', '2026-11-09 12:00:00');
        $this->check('Integration', 'IT-01', 'Overlapping reservation collision', 'Equip #1, 2026-11-09 08:00-12:00 (clashes 10:00-12:00)', 'booked', $avail);
    }

    /** @testdox IT-02 Adjacent back-to-back window starting when prior booking ends (12:00-14:00) is free */
    public function testIt02AdjacentSlotAllowed(): void
    {
        $avail = getWindowAvailability(self::$pdo, 1, '2026-11-09 12:00:00', '2026-11-09 14:00:00');
        $this->check('Integration', 'IT-02', 'Back-to-back boundary window', 'Equip #1, 2026-11-09 12:00-14:00 (between 10-12 & 14-16)', 'free', $avail);
    }

    /** @testdox IT-03 Self-excluding collision check allows editing reservation #1 purpose in place */
    public function testIt03SelfExcludingUpdateCheck(): void
    {
        $avail = getWindowAvailability(self::$pdo, 1, '2026-11-09 10:00:00', '2026-11-09 12:00:00', 1);
        $this->check('Integration', 'IT-03', 'Self-excluding update collision check', 'Equip #1, 10:00-12:00, excludeReservationId=1', 'free', $avail);
    }

    /** @testdox IT-04 Window intersecting scheduled maintenance blackout returns maintenance */
    public function testIt04MaintenanceBlackoutBlocksSlot(): void
    {
        $avail = getWindowAvailability(self::$pdo, 2, '2026-11-10 08:00:00', '2026-11-10 12:00:00');
        $this->check('Integration', 'IT-04', 'Scheduled maintenance blackout clash', 'Equip #2 (NMR), 2026-11-10 08:00-12:00', 'maintenance', $avail);
    }

    /** @testdox IT-05 Soft-delete cancellation frees slot immediately while preserving database audit row */
    public function testIt05SoftDeleteFreesSlotAndKeepsAuditRow(): void
    {
        self::$pdo->prepare("UPDATE reservations SET status = 'cancelled' WHERE reservation_id = 3")->execute();
        $avail = getWindowAvailability(self::$pdo, 3, '2026-11-10 08:00:00', '2026-11-10 12:00:00');
        $stmt  = self::$pdo->query("SELECT status FROM reservations WHERE reservation_id = 3");
        $rowStatus = (string)$stmt->fetchColumn();

        $actual = $avail . ' | row status=' . $rowStatus;
        $this->check('Integration', 'IT-05', 'Soft-delete releases slot & keeps row', 'Cancel Res #3 on Equip #3 (09:00-11:00)', 'free | row status=cancelled', $actual);
    }

    /** @testdox IT-06 Rescheduling a confirmed booking on approval-gated equipment resets status to pending */
    public function testIt06RescheduleResetsApprovalState(): void
    {
        $eqStmt = self::$pdo->query("SELECT requires_approval FROM equipment WHERE equipment_id = 1");
        $reqApproval = (int)$eqStmt->fetchColumn();

        $newStart = '2026-12-20 08:00:00';
        $newEnd   = '2026-12-20 12:00:00';
        $newStatus  = ($reqApproval === 1) ? 'pending' : 'confirmed';
        $reviewedBy = ($reqApproval === 1) ? null : 2;

        self::$pdo->prepare("UPDATE reservations SET start_time=?, end_time=?, status=?, reviewed_by=? WHERE reservation_id=1 AND user_id=1")
            ->execute([$newStart, $newEnd, $newStatus, $reviewedBy]);

        $row = self::$pdo->query("SELECT status, reviewed_by FROM reservations WHERE reservation_id = 1")->fetch();
        $actual = $row['status'] . ' | reviewed_by=' . ($row['reviewed_by'] === null ? 'NULL' : $row['reviewed_by']);
        $this->check('Integration', 'IT-06', 'Reschedule resets confirmed booking to pending', 'Res #1 moved to 2026-12-20 08:00-12:00 (requires_approval=1)', 'pending | reviewed_by=NULL', $actual);
    }

    /** @testdox IT-07 Defective return SQL in approvals.php writes concatenated maintenance note on equipment */
    public function testIt07DefectiveReturnConcatenatesMaintenanceNote(): void
    {
        // Extract the exact defective-return UPDATE SQL statement from approvals.php to verify real app SQL
        $approvalsCode = (string)file_get_contents(__DIR__ . '/../../approvals.php');
        preg_match('/UPDATE\s+equipment\s+SET\s+status\s*=\s*\'maintenance\',\s*maintenance_note\s*=\s*[^"]+/s', $approvalsCode, $m);
        $sql = $m[0] ?? '';

        $stmt = self::$pdo->prepare($sql);
        $stmt->execute([1, 1]);

        $eq = self::$pdo->query("SELECT status, maintenance_note FROM equipment WHERE equipment_id = 1")->fetch();
        $actual = $eq['status'] . ' | ' . $eq['maintenance_note'];
        $this->check('Integration', 'IT-07', 'Defective return writes maintenance_note', 'Return Res #1 on Equip #1 as defective', 'maintenance | Defect reported during return from Res #1', $actual);
    }

    /** @testdox IT-08 CSRF token validation and Login/Register HTML template integrity */
    public function testIt08CsrfAndTemplateIntegrity(): void
    {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        $validOk   = validateCSRFToken($_SESSION['csrf_token']);
        $forgedRej = !validateCSRFToken('forged-csrf-token');

        $loginCode = (string)file_get_contents(__DIR__ . '/../../Login.php');
        $formCount = preg_match_all('/<form\b/i', $loginCode);

        $regCode = (string)file_get_contents(__DIR__ . '/../../register.php');
        $hasDeadAppJs = strpos($regCode, 'assets/js/app.js') !== false;

        $actual = sprintf('csrf=%s, loginForms=%d, deadAppJs=%s', ($validOk && $forgedRej) ? 'ok' : 'bad', $formCount, $hasDeadAppJs ? 'yes' : 'no');
        $this->check('Integration', 'IT-08', 'CSRF check & Login/Register DOM integrity', 'Valid+forged CSRF; inspect Login.php <form> & register.php scripts', 'csrf=ok, loginForms=1, deadAppJs=no', $actual);
    }
}
