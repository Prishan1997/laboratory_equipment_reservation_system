<?php
/**
 * Pure Input Validation Functions (Extracted for Deterministic Unit Testing)
 * Laboratory Equipment Reservation System (LERS)
 * Author: Prishan Samarasinghe (MSc IT)
 */

declare(strict_types=1);

/**
 * Validate whether a string is a real Gregorian calendar date in YYYY-MM-DD format.
 * Rejects impossible calendar dates such as 2026-02-30 that DateTimeImmutable would roll over.
 */
function isValidIsoCalendarDate(string $date): bool
{
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m)) {
        return false;
    }
    return checkdate((int)$m[2], (int)$m[3], (int)$m[1]);
}

/**
 * Pure validation for Researcher & Student Account Registration (register.php).
 *
 * @param array<string, mixed> $input
 * @return string|null Null when valid, or the human-readable validation error message.
 */
function validateRegistrationInput(array $input): ?string
{
    $fullName        = trim((string)($input['full_name'] ?? ''));
    $email           = trim((string)($input['email'] ?? ''));
    $idNumber        = trim((string)($input['id_number'] ?? ''));
    $role            = trim((string)($input['role'] ?? 'student'));
    $password        = (string)($input['password'] ?? '');
    $confirmPassword = (string)($input['confirm_password'] ?? '');
    $safetyAgreement = !empty($input['safety_agreement']);

    if ($fullName === '' || $email === '' || $idNumber === '') {
        return 'Please complete all required identity credentials.';
    }
    if (strlen($email) > 120 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return 'Please provide a valid institutional email address.';
    }
    if (!in_array($role, ['student', 'supervisor', 'admin'], true)) {
        return 'Invalid stakeholder role selected.';
    }
    if (strlen($password) < 6) {
        return 'Security policy requires a password of at least 6 characters.';
    }
    if (strlen($password) > 72) {
        return 'Password must not exceed 72 characters.';
    }
    if ($password !== $confirmPassword) {
        return 'The entered passwords do not match. Please verify.';
    }
    if (!$safetyAgreement) {
        return 'You must confirm adherence to the Laboratory Safety Protocols.';
    }

    return null;
}

/**
 * Pure validation for Fixed 4-Hour Slot Reservation Requests (reserve.php).
 * Accepts $nowTs explicitly so time-dependent boundary checks are deterministic under PHPUnit.
 *
 * @param array{index:int,start:string,end:string,label:string}|null $slot
 * @return string|null Null when valid, or the validation error message.
 */
function validateReservationRequest(?array $slot, string $purpose, string $equipmentStatus, int $nowTs): ?string
{
    $cleanPurpose = trim($purpose);

    if ($equipmentStatus === 'decommissioned') {
        return 'This equipment has been permanently decommissioned.';
    }
    if ($slot === null) {
        return 'Please select one of the available 4-hour time slots.';
    }
    if ($cleanPurpose === '') {
        return 'Research Purpose / Thesis Description is mandatory.';
    }
    if (mb_strlen($cleanPurpose, 'UTF-8') > 500) {
        return 'Research Purpose must be 500 characters or fewer.';
    }
    if (strtotime($slot['start']) <= $nowTs) {
        return 'The selected time slot has already started or passed. Please choose a future slot.';
    }
    if ($equipmentStatus === 'maintenance') {
        return 'Cannot reserve: Equipment is declared under active maintenance.';
    }

    return null;
}

/**
 * Pure validation for Preventative Maintenance Blackout Declarations (maintenance.php).
 *
 * @return string|null Null when valid, or the validation error message.
 */
function validateMaintenanceWindow(int $equipmentId, string $startDatetime, string $endDatetime, string $notes): ?string
{
    if ($equipmentId <= 0 || trim($startDatetime) === '' || trim($endDatetime) === '' || trim($notes) === '') {
        return 'Please complete all required blackout and servicing fields.';
    }

    $startTs = strtotime($startDatetime);
    $endTs   = strtotime($endDatetime);

    if (!$startTs || !$endTs || $endTs <= $startTs) {
        return 'End datetime must be later than the declared maintenance start datetime.';
    }

    return null;
}
