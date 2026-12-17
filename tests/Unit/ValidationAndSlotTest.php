<?php
/**
 * Unit Test Suite: Pure Input Validation & Fixed 4-Hour Slot Engine
 * Laboratory Equipment Reservation System (LERS)
 */

declare(strict_types=1);

final class ValidationAndSlotTest extends LersTestCase
{
    private const FIXED_NOW = 1796990400; // 2026-12-11 12:00:00 UTC/Local baseline

    /**
     * @return array<string, mixed>
     */
    private function validRegistrationPayload(array $overrides = []): array
    {
        return array_merge([
            'full_name'        => 'Kasun Bandara',
            'email'            => 'k.bandara@science.ac.lk',
            'id_number'        => 'ST-2026-112',
            'role'             => 'student',
            'department'       => 'Department of Physics & Nanotechnology',
            'password'         => 'NanoLab2026!',
            'confirm_password' => 'NanoLab2026!',
            'safety_agreement' => '1',
        ], $overrides);
    }

    /** @testdox UT-01 Valid new student registration payload */
    public function testUt01ValidStudentRegistration(): void
    {
        $actual = validateRegistrationInput($this->validRegistrationPayload());
        $this->check('Unit', 'UT-01', 'Valid new student registration', 'full_name "Kasun Bandara", email "k.bandara@science.ac.lk", id "ST-2026-112", 12-char password, role "student", safety=1', null, $actual);
    }

    /** @testdox UT-02 Registration with empty full name */
    public function testUt02EmptyFullName(): void
    {
        $actual = validateRegistrationInput($this->validRegistrationPayload(['full_name' => '   ']));
        $this->check('Unit', 'UT-02', 'Empty full name (whitespace)', 'full_name "   "', 'Please complete all required identity credentials.', $actual);
    }

    /** @testdox UT-03 Institutional email missing @ symbol */
    public function testUt03InvalidEmailFormat(): void
    {
        $actual = validateRegistrationInput($this->validRegistrationPayload(['email' => 'k.bandara.science.ac.lk']));
        $this->check('Unit', 'UT-03', 'Email without @ symbol', 'email "k.bandara.science.ac.lk"', 'Please provide a valid institutional email address.', $actual);
    }

    /** @testdox UT-04 Institutional email exceeding 120-character column boundary */
    public function testUt04EmailExceedsMaxLength(): void
    {
        $longEmail = str_repeat('a', 110) . '@science.ac.lk'; // 124 chars
        $actual = validateRegistrationInput($this->validRegistrationPayload(['email' => $longEmail]));
        $this->check('Unit', 'UT-04', 'Email longer than 120 chars', '124-character email', 'Please provide a valid institutional email address.', $actual);
    }

    /** @testdox UT-05 Password below 6-character lower boundary (5 chars) */
    public function testUt05PasswordTooShortBoundary(): void
    {
        $actual = validateRegistrationInput($this->validRegistrationPayload(['password' => 'Lab12', 'confirm_password' => 'Lab12']));
        $this->check('Unit', 'UT-05', 'Password of 5 characters', 'password "Lab12"', 'Security policy requires a password of at least 6 characters.', $actual);
    }

    /** @testdox UT-06 Password exactly at 6-character lower boundary */
    public function testUt06PasswordExactMinBoundary(): void
    {
        $actual = validateRegistrationInput($this->validRegistrationPayload(['password' => 'Lab123', 'confirm_password' => 'Lab123']));
        $this->check('Unit', 'UT-06', 'Password of exactly 6 characters', 'password "Lab123"', null, $actual);
    }

    /** @testdox UT-07 Password exceeding 72-character Bcrypt upper boundary */
    public function testUt07PasswordExceedsBcryptBoundary(): void
    {
        $p73 = str_repeat('P', 73);
        $actual = validateRegistrationInput($this->validRegistrationPayload(['password' => $p73, 'confirm_password' => $p73]));
        $this->check('Unit', 'UT-07', 'Password of 73 characters', 'password "P" x 73', 'Password must not exceed 72 characters.', $actual);
    }

    /** @testdox UT-08 Password confirmation mismatch */
    public function testUt08PasswordConfirmationMismatch(): void
    {
        $actual = validateRegistrationInput($this->validRegistrationPayload(['password' => 'NanoLab2026', 'confirm_password' => 'NanoLab2025']));
        $this->check('Unit', 'UT-08', 'Confirmation password mismatch', '"NanoLab2026" vs "NanoLab2025"', 'The entered passwords do not match. Please verify.', $actual);
    }

    /** @testdox UT-09 Unchecked laboratory safety protocol agreement */
    public function testUt09UncheckedSafetyAgreement(): void
    {
        $actual = validateRegistrationInput($this->validRegistrationPayload(['safety_agreement' => '']));
        $this->check('Unit', 'UT-09', 'Safety agreement unchecked', 'safety_agreement = ""', 'You must confirm adherence to the Laboratory Safety Protocols.', $actual);
    }

    /** @testdox UT-10 Non-existent stakeholder role rejected */
    public function testUt10InvalidRole(): void
    {
        $actual = validateRegistrationInput($this->validRegistrationPayload(['role' => 'guest']));
        $this->check('Unit', 'UT-10', 'Unrecognized role value', 'role "guest"', 'Invalid stakeholder role selected.', $actual);
    }

    /** @testdox UT-11 Daily fixed 4-hour slot engine produces 6 contiguous windows */
    public function testUt11DailySixSlotGrid(): void
    {
        $slots = getDailySlots('2026-12-15');
        $summary = count($slots) . ' slots: ' . $slots[0]['label'] . ' .. ' . $slots[5]['label'];
        $this->check('Unit', 'UT-11', 'Daily 4-hour slot partitioning', 'date "2026-12-15"', '6 slots: 00:00 – 04:00 .. 20:00 – 24:00', $summary);
    }

    /** @testdox UT-12 Valid lower and upper slot index boundaries (0 and 5) */
    public function testUt12ValidSlotIndexBoundaries(): void
    {
        $s0 = getSlotByIndex('2026-12-15', 0);
        $s5 = getSlotByIndex('2026-12-15', 5);
        $actual = ($s0['start'] ?? '') . ' | ' . ($s5['end'] ?? '');
        $this->check('Unit', 'UT-12', 'Slot index boundaries 0 and 5', 'date "2026-12-15", index 0 & 5', '2026-12-15 00:00:00 | 2026-12-16 00:00:00', $actual);
    }

    /** @testdox UT-13 Out-of-bounds slot indices (-1 and 6) return null */
    public function testUt13OutOfBoundsSlotIndices(): void
    {
        $neg = getSlotByIndex('2026-12-15', -1);
        $six = getSlotByIndex('2026-12-15', 6);
        $actual = ($neg === null && $six === null) ? 'Both rejected (null)' : 'Accepted invalid index';
        $this->check('Unit', 'UT-13', 'Out-of-bounds slot indices -1 and 6', 'index -1 and index 6', 'Both rejected (null)', $actual);
    }

    /** @testdox UT-14 Impossible calendar date (2026-02-30) is refused without rolling into March */
    public function testUt14ImpossibleCalendarDateRejected(): void
    {
        $slot = getSlotByIndex('2026-02-30', 2);
        $actual = $slot === null ? 'Refused (null)' : ('Rolled over to ' . $slot['start']);
        $this->check('Unit', 'UT-14', 'Non-existent date 30 Feb 2026', 'date "2026-02-30", index 2', 'Refused (null)', $actual);
    }

    /** @testdox UT-15 Renewal window rolls cleanly across midnight to next day 00:00-04:00 */
    public function testUt15NextSlotWindowMidnightRollover(): void
    {
        $next = getNextSlotWindow('2026-12-16 00:00:00');
        $actual = $next['start'] . ' -> ' . $next['end'];
        $this->check('Unit', 'UT-15', 'Next slot window at midnight boundary', 'endDateTime "2026-12-16 00:00:00"', '2026-12-16 00:00:00 -> 2026-12-16 04:00:00', $actual);
    }

    /** @testdox UT-16 Valid future 4-hour reservation request passes validation */
    public function testUt16ValidFutureReservation(): void
    {
        $now  = (int)strtotime('2026-12-11 12:00:00');
        $slot = getSlotByIndex('2026-12-12', 3); // 12:00 - 16:00 tomorrow
        $actual = validateReservationRequest($slot, 'TEM diffraction study of TiO2 nanowires.', 'operational', $now);
        $this->check('Unit', 'UT-16', 'Valid future 4-hour reservation', '2026-12-12 12:00-16:00 (now 2026-12-11 12:00), operational', null, $actual);
    }

    /** @testdox UT-17 Empty or whitespace-only research purpose rejected */
    public function testUt17EmptyResearchPurpose(): void
    {
        $now  = (int)strtotime('2026-12-11 12:00:00');
        $slot = getSlotByIndex('2026-12-12', 3);
        $actual = validateReservationRequest($slot, '   ', 'operational', $now);
        $this->check('Unit', 'UT-17', 'Research purpose left blank', 'purpose "   "', 'Research Purpose / Thesis Description is mandatory.', $actual);
    }

    /** @testdox UT-18 Multibyte UTF-8 purpose at 500-char limit passes while 501 fails */
    public function testUt18MultibytePurposeBoundary(): void
    {
        $now  = (int)strtotime('2026-12-11 12:00:00');
        $slot = getSlotByIndex('2026-12-12', 3);
        $ok500  = validateReservationRequest($slot, str_repeat('μ', 500), 'operational', $now);
        $err501 = validateReservationRequest($slot, str_repeat('μ', 501), 'operational', $now);
        $actual = ($ok500 === null ? '500 OK' : '500 Err') . ' | ' . ($err501 ?? 'none');
        $this->check('Unit', 'UT-18', 'UTF-8 purpose boundary (500 vs 501 chars)', '"μ" x 500 (1000B) & "μ" x 501', '500 OK | Research Purpose must be 500 characters or fewer.', $actual);
    }

    /** @testdox UT-19 Slot starting exactly at current timestamp is rejected */
    public function testUt19SlotStartingExactlyNowRejected(): void
    {
        $now  = (int)strtotime('2026-12-11 12:00:00');
        $slot = getSlotByIndex('2026-12-11', 3); // starts 2026-12-11 12:00:00
        $actual = validateReservationRequest($slot, 'Thin-film substrate characterization.', 'operational', $now);
        $this->check('Unit', 'UT-19', 'Slot start equals current clock', 'slot 12:00-16:00 (now 12:00:00)', 'The selected time slot has already started or passed. Please choose a future slot.', $actual);
    }

    /** @testdox UT-20 Equipment in maintenance state rejects reservation */
    public function testUt20MaintenanceEquipmentRejected(): void
    {
        $now  = (int)strtotime('2026-12-11 12:00:00');
        $slot = getSlotByIndex('2026-12-12', 3);
        $actual = validateReservationRequest($slot, 'NMR organic synthesis verification.', 'maintenance', $now);
        $this->check('Unit', 'UT-20', 'Equipment status is maintenance', 'status "maintenance"', 'Cannot reserve: Equipment is declared under active maintenance.', $actual);
    }

    /** @testdox UT-21 Maintenance blackout with end time before start time is rejected */
    public function testUt21InvertedMaintenanceWindow(): void
    {
        $actual = validateMaintenanceWindow(1, '2026-12-14T18:00', '2026-12-14T08:00', 'Cryo-probe calibration');
        $this->check('Unit', 'UT-21', 'Maintenance end before start', 'start 18:00, end 08:00', 'End datetime must be later than the declared maintenance start datetime.', $actual);
    }

    /** @testdox UT-22 XSS payload is HTML-entity escaped by sanitize() */
    public function testUt22XssPayloadSanitized(): void
    {
        $actual = sanitize('<script>alert("xss")</script>');
        $this->check('Unit', 'UT-22', 'XSS script tag sanitization', '<script>alert("xss")</script>', '&lt;script&gt;alert(&quot;xss&quot;)&lt;/script&gt;', $actual);
    }
}
