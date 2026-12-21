<?php
/**
 * System, API Endpoint & Regression Test Suite (Live Apache HTTP Verification)
 * Laboratory Equipment Reservation System (LERS)
 * Author: Prishan Samarasinghe (MSc IT)
 */

declare(strict_types=1);

final class HttpEndpointSystemTest extends LersTestCase
{
    private const BASE_URL = 'http://localhost/laboratory_equipment_reservation_system';
    private string $cookieFile = '';

    protected function setUp(): void
    {
        $this->cookieFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lers_sys_' . uniqid('', true) . '.txt';
    }

    protected function tearDown(): void
    {
        if ($this->cookieFile !== '' && file_exists($this->cookieFile)) {
            @unlink($this->cookieFile);
        }
    }

    /**
     * Execute a raw HTTP request via cURL without auto-following redirects so headers, status codes,
     * cookies, and response bodies can be inspected precisely.
     *
     * @param array<string, mixed>|null $postFields
     * @return array{status:int, headers:string, body:string, content_type:string, location:string}
     */
    private function httpRequest(string $path, string $method = 'GET', ?array $postFields = null): array
    {
        $ch = curl_init(self::BASE_URL . '/' . ltrim($path, '/'));
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER         => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_COOKIEJAR      => $this->cookieFile,
            CURLOPT_COOKIEFILE     => $this->cookieFile,
            CURLOPT_TIMEOUT        => 10,
        ]);

        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($postFields ?? []));
        }

        $raw = (string)curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $headerSize = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $contentType = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
        curl_close($ch);

        $headers = substr($raw, 0, $headerSize);
        $body    = substr($raw, $headerSize);
        $location = '';
        if (preg_match('/^Location:\s*(.+)$/mi', $headers, $m)) {
            $location = trim($m[1]);
        }

        return [
            'status'       => $status,
            'headers'      => $headers,
            'body'         => $body,
            'content_type' => $contentType,
            'location'     => $location,
        ];
    }

    private function extractCsrf(string $html): string
    {
        if (preg_match('/name="csrf_token"\s+value="([a-f0-9]+)"/i', $html, $m)) {
            return $m[1];
        }
        return '';
    }

    private function signInAs(string $identifier, string $password, string $role): array
    {
        $loginGet = $this->httpRequest('Login.php', 'GET');
        $csrf = $this->extractCsrf($loginGet['body']);
        return $this->httpRequest('Login.php', 'POST', [
            'csrf_token' => $csrf,
            'identifier' => $identifier,
            'password'   => $password,
            'role'       => $role,
        ]);
    }

    /** @testdox ST-01 Unauthenticated request to protected route redirects with zero leaked HTML body */
    public function testSt01UnauthenticatedRedirectLeaksZeroHtml(): void
    {
        $res = $this->httpRequest('approvals.php', 'GET');
        $actual = sprintf('HTTP %d -> %s | bodyBytes=%d', $res['status'], $res['location'], strlen($res['body']));
        $this->check('System', 'ST-01', 'Unauthenticated guard leaks 0 HTML bytes', 'GET /approvals.php (no session)', 'HTTP 302 -> login.php | bodyBytes=0', $actual);
    }

    /** @testdox ST-02 Valid student login issues HttpOnly+SameSite=Strict session and redirects to catalog */
    public function testSt02StudentAuthenticationAndCookieSecurity(): void
    {
        $res = $this->signInAs('prishan.s@science.ac.lk', 'Password123!', 'student');
        $hasSecureFlags = (stripos($res['headers'], 'HttpOnly') !== false) && (stripos($res['headers'], 'SameSite=Strict') !== false);
        $actual = sprintf('HTTP %d -> %s | cookieFlags=%s', $res['status'], $res['location'], $hasSecureFlags ? 'HttpOnly+Strict' : 'missing');
        $this->check('System', 'ST-02', 'Student POST /Login.php auth & cookie flags', 'POST /Login.php (student credentials)', 'HTTP 302 -> catalog.php | cookieFlags=HttpOnly+Strict', $actual);
    }

    /** @testdox ST-03 Role-mismatch login attempt is rejected with HTTP 200 error alert and no redirect */
    public function testSt03RoleMismatchLoginRejected(): void
    {
        $res = $this->signInAs('prishan.s@science.ac.lk', 'Password123!', 'admin');
        $blocked = ($res['status'] === 200 && strpos($res['body'], 'Access Mismatch') !== false);
        $actual = $blocked ? 'Blocked with Access Mismatch alert' : ('Unexpected HTTP ' . $res['status']);
        $this->check('System', 'ST-03', 'Role mismatch on POST /Login.php blocked', 'Student credentials with role="admin"', 'Blocked with Access Mismatch alert', $actual);
    }

    /** @testdox ST-04 Catalog filter endpoint returns matching apparatus and escapes reflected XSS payloads */
    public function testSt04CatalogFilterAndXssReflectionDefense(): void
    {
        $this->signInAs('prishan.s@science.ac.lk', 'Password123!', 'student');
        $xss = '<script>alert(1)</script>';
        $res = $this->httpRequest('catalog.php?keyword=' . urlencode($xss), 'GET');
        $safe = ($res['status'] === 200 && strpos($res['body'], $xss) === false && strpos($res['body'], '&lt;script&gt;alert(1)&lt;/script&gt;') !== false);
        $actual = $safe ? 'HTTP 200 | Reflected XSS escaped' : 'Unescaped or bad status';
        $this->check('System', 'ST-04', 'GET /catalog.php XSS & filter safety', 'GET /catalog.php?keyword=<script>alert(1)</script>', 'HTTP 200 | Reflected XSS escaped', $actual);
    }

    /** @testdox ST-05 Student probing CSV export API receives true HTTP 403 Forbidden instead of HTML redirect */
    public function testSt05UnauthorizedStudentCsvExportReturns403(): void
    {
        $this->signInAs('prishan.s@science.ac.lk', 'Password123!', 'student');
        $res = $this->httpRequest('reports.php?export=csv', 'GET');
        $actual = sprintf('HTTP %d | isHtmlRedirect=%s', $res['status'], $res['location'] !== '' ? 'yes' : 'no');
        $this->check('System', 'ST-05', 'Unauthorized CSV export returns HTTP 403', 'Student GET /reports.php?export=csv', 'HTTP 403 | isHtmlRedirect=no', $actual);
    }

    /** @testdox ST-06 Admin CSV export endpoint streams RFC-4180 UTF-8 CSV and sanitizes malformed date params */
    public function testSt06AdminCsvExportValidatesDatesAndStreamsCsv(): void
    {
        $this->signInAs('admin@science.ac.lk', 'Password123!', 'admin');
        $badParam = '2026-99-99"evil';
        $res = $this->httpRequest('reports.php?export=csv&start_date=' . urlencode($badParam) . '&end_date=2026-11-30', 'GET');
        $isCsv = stripos($res['content_type'], 'text/csv') !== false;
        $headerClean = stripos($res['headers'], '2026-99-99') === false && stripos($res['headers'], 'evil') === false;
        $hasBomAndCols = strpos($res['body'], "Reservation Ref ID") !== false;

        $actual = sprintf('HTTP %d | csv=%s | sanitizedDisposition=%s | headerCols=%s',
            $res['status'],
            $isCsv ? 'yes' : 'no',
            $headerClean ? 'yes' : 'no',
            $hasBomAndCols ? 'yes' : 'no'
        );
        $this->check('System', 'ST-06', 'Admin CSV export & date param sanitization', 'GET /reports.php?export=csv&start_date=2026-99-99"evil', 'HTTP 200 | csv=yes | sanitizedDisposition=yes | headerCols=yes', $actual);
    }

    /** @testdox ST-07 POST /approvals.php rejects out-of-order checkout on a cancelled booking & invalid ENUM */
    public function testSt07ApprovalsEndpointEnforcesLifecycleStateAndEnum(): void
    {
        $pdo = getDBConnection();
        $origStatus = (string)$pdo->query("SELECT status FROM reservations WHERE reservation_id = 1")->fetchColumn();

        // Force reservation #1 to 'cancelled' temporarily, then send out-of-order checkout & invalid return_condition via HTTP POST
        $pdo->exec("UPDATE reservations SET status = 'cancelled' WHERE reservation_id = 1");

        try {
            $this->signInAs('supervisor@science.ac.lk', 'Password123!', 'supervisor');
            $queueGet = $this->httpRequest('approvals.php', 'GET');
            $csrf = $this->extractCsrf($queueGet['body']);

            // Attempt illegal transition: cancelled -> checked_out
            $this->httpRequest('approvals.php', 'POST', [
                'csrf_token'     => $csrf,
                'action'         => 'checkout',
                'reservation_id' => 1,
            ]);
            $afterIllegalCheckout = (string)$pdo->query("SELECT status FROM reservations WHERE reservation_id = 1")->fetchColumn();

            // Attempt return with unwhitelisted return_condition on cancelled booking
            $resInvalidEnum = $this->httpRequest('approvals.php', 'POST', [
                'csrf_token'       => $csrf,
                'action'           => 'return',
                'reservation_id'   => 1,
                'return_condition' => 'shattered_lens_invalid_enum',
            ]);
            $afterIllegalReturn = (string)$pdo->query("SELECT status FROM reservations WHERE reservation_id = 1")->fetchColumn();

            $actual = sprintf('afterCheckout=%s | afterReturn=%s | httpStatus=%d', $afterIllegalCheckout, $afterIllegalReturn, $resInvalidEnum['status']);
            $this->check('System', 'ST-07', 'Approvals endpoint state & ENUM guard', 'POST /approvals.php checkout & invalid ENUM on cancelled Res #1', 'afterCheckout=cancelled | afterReturn=cancelled | httpStatus=302', $actual);
        } finally {
            $stmt = $pdo->prepare("UPDATE reservations SET status = ? WHERE reservation_id = 1");
            $stmt->execute([$origStatus]);
        }
    }

    /** @testdox ST-08 End-to-end booking creation, flash message persistence across PRG redirect, and cancellation */
    public function testSt08EndToEndCreateFlashPersistenceAndCancel(): void
    {
        $this->signInAs('prishan.s@science.ac.lk', 'Password123!', 'student');
        $futureDate = date('Y-m-d', strtotime('+25 days'));

        $formGet = $this->httpRequest('reserve.php?id=4&date=' . $futureDate, 'GET');
        $csrf = $this->extractCsrf($formGet['body']);

        // Create booking on auto-confirmed Equipment #4 (Lambda 950 UV/Vis/NIR), slot 2 (08:00-12:00)
        $postCreate = $this->httpRequest('reserve.php?id=4&date=' . $futureDate, 'POST', [
            'csrf_token' => $csrf,
            'slot_date'  => $futureDate,
            'slot_index' => '2',
            'purpose'    => 'Automated Chapter 8 System & Regression Test Booking',
        ]);

        // Follow redirect to my_bookings.php and verify flash banner survived PRG redirect!
        $dashGet = $this->httpRequest('my_bookings.php', 'GET');
        $flashSurvived = preg_match('/Reservation request #(\d+) successfully submitted/i', $dashGet['body'], $m) === 1;
        $newResId = isset($m[1]) ? (int)$m[1] : 0;

        // Clean up via real POST /my_bookings.php cancel_booking endpoint, then delete test row
        $cancelledOk = false;
        if ($newResId > 0) {
            $dashCsrf = $this->extractCsrf($dashGet['body']);
            $this->httpRequest('my_bookings.php', 'POST', [
                'csrf_token'     => $dashCsrf,
                'action'         => 'cancel_booking',
                'reservation_id' => $newResId,
            ]);
            $pdo = getDBConnection();
            $st = (string)$pdo->query("SELECT status FROM reservations WHERE reservation_id = " . $newResId)->fetchColumn();
            $cancelledOk = ($st === 'cancelled');
            $pdo->exec("DELETE FROM notifications WHERE message LIKE '%" . $newResId . "%'");
            $pdo->exec("DELETE FROM reservations WHERE reservation_id = " . $newResId);
        }

        $actual = sprintf('createHttp=%d | flashSurvived=%s | cancelledViaApi=%s',
            $postCreate['status'],
            $flashSurvived ? 'yes' : 'no',
            $cancelledOk ? 'yes' : 'no'
        );
        $this->check('System', 'ST-08', 'E2E create, PRG flash & cancel lifecycle', 'POST /reserve.php -> GET /my_bookings.php -> POST cancel_booking', 'createHttp=302 | flashSurvived=yes | cancelledViaApi=yes', $actual);
    }
}
