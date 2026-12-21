# LERS Automated Test Execution Report

Generated automatically by PHPUnit (`php -c C:\xampp\php\php.ini tools\phpunit.phar --testdox`).

- **Run Timestamp:** Sun 20 Dec 2026, 06:09:52
- **Runtime:** PHP 8.0.30, PHPUnit 9.6.39
- **Summary:** 38 cases executed — **38 Passed**, **0 Failed**

## Unit Test Cases

| ID | Test Case | Input | Expected Result | Actual Result | Status |
| :--- | :--- | :--- | :--- | :--- | :--- |
| UT-01 | Valid new student registration | full_name "Kasun Bandara", email "k.bandara@science.ac.lk", id "ST-2026-112", 12-char password, role "student", safety=1 | No error (null) | No error (null) | Pass |
| UT-02 | Empty full name (whitespace) | full_name "   " | Please complete all required identity credentials. | Please complete all required identity credentials. | Pass |
| UT-03 | Email without @ symbol | email "k.bandara.science.ac.lk" | Please provide a valid institutional email address. | Please provide a valid institutional email address. | Pass |
| UT-04 | Email longer than 120 chars | 124-character email | Please provide a valid institutional email address. | Please provide a valid institutional email address. | Pass |
| UT-05 | Password of 5 characters | password "Lab12" | Security policy requires a password of at least 6 characters. | Security policy requires a password of at least 6 characters. | Pass |
| UT-06 | Password of exactly 6 characters | password "Lab123" | No error (null) | No error (null) | Pass |
| UT-07 | Password of 73 characters | password "P" x 73 | Password must not exceed 72 characters. | Password must not exceed 72 characters. | Pass |
| UT-08 | Confirmation password mismatch | "NanoLab2026" vs "NanoLab2025" | The entered passwords do not match. Please verify. | The entered passwords do not match. Please verify. | Pass |
| UT-09 | Safety agreement unchecked | safety_agreement = "" | You must confirm adherence to the Laboratory Safety Protocols. | You must confirm adherence to the Laboratory Safety Protocols. | Pass |
| UT-10 | Unrecognized role value | role "guest" | Invalid stakeholder role selected. | Invalid stakeholder role selected. | Pass |
| UT-11 | Daily 4-hour slot partitioning | date "2026-12-15" | 6 slots: 00:00 – 04:00 .. 20:00 – 24:00 | 6 slots: 00:00 – 04:00 .. 20:00 – 24:00 | Pass |
| UT-12 | Slot index boundaries 0 and 5 | date "2026-12-15", index 0 & 5 | 2026-12-15 00:00:00 \| 2026-12-16 00:00:00 | 2026-12-15 00:00:00 \| 2026-12-16 00:00:00 | Pass |
| UT-13 | Out-of-bounds slot indices -1 and 6 | index -1 and index 6 | Both rejected (null) | Both rejected (null) | Pass |
| UT-14 | Non-existent date 30 Feb 2026 | date "2026-02-30", index 2 | Refused (null) | Refused (null) | Pass |
| UT-15 | Next slot window at midnight boundary | endDateTime "2026-12-16 00:00:00" | 2026-12-16 00:00:00 -> 2026-12-16 04:00:00 | 2026-12-16 00:00:00 -> 2026-12-16 04:00:00 | Pass |
| UT-16 | Valid future 4-hour reservation | 2026-12-12 12:00-16:00 (now 2026-12-11 12:00), operational | No error (null) | No error (null) | Pass |
| UT-17 | Research purpose left blank | purpose "   " | Research Purpose / Thesis Description is mandatory. | Research Purpose / Thesis Description is mandatory. | Pass |
| UT-18 | UTF-8 purpose boundary (500 vs 501 chars) | "μ" x 500 (1000B) & "μ" x 501 | 500 OK \| Research Purpose must be 500 characters or fewer. | 500 OK \| Research Purpose must be 500 characters or fewer. | Pass |
| UT-19 | Slot start equals current clock | slot 12:00-16:00 (now 12:00:00) | The selected time slot has already started or passed. Please choose a future slot. | The selected time slot has already started or passed. Please choose a future slot. | Pass |
| UT-20 | Equipment status is maintenance | status "maintenance" | Cannot reserve: Equipment is declared under active maintenance. | Cannot reserve: Equipment is declared under active maintenance. | Pass |
| UT-21 | Maintenance end before start | start 18:00, end 08:00 | End datetime must be later than the declared maintenance start datetime. | End datetime must be later than the declared maintenance start datetime. | Pass |
| UT-22 | XSS script tag sanitization | <script>alert("xss")</script> | &lt;script&gt;alert(&quot;xss&quot;)&lt;/script&gt; | &lt;script&gt;alert(&quot;xss&quot;)&lt;/script&gt; | Pass |

## Integration & Database Test Cases

| ID | Test Case | Input | Expected Result | Actual Result | Status |
| :--- | :--- | :--- | :--- | :--- | :--- |
| IT-01 | Overlapping reservation collision | Equip #1, 2026-11-09 08:00-12:00 (clashes 10:00-12:00) | booked | booked | Pass |
| IT-02 | Back-to-back boundary window | Equip #1, 2026-11-09 12:00-14:00 (between 10-12 & 14-16) | free | free | Pass |
| IT-03 | Self-excluding update collision check | Equip #1, 10:00-12:00, excludeReservationId=1 | free | free | Pass |
| IT-04 | Scheduled maintenance blackout clash | Equip #2 (NMR), 2026-11-10 08:00-12:00 | maintenance | maintenance | Pass |
| IT-05 | Soft-delete releases slot & keeps row | Cancel Res #3 on Equip #3 (09:00-11:00) | free \| row status=cancelled | free \| row status=cancelled | Pass |
| IT-06 | Reschedule resets confirmed booking to pending | Res #1 moved to 2026-12-20 08:00-12:00 (requires_approval=1) | pending \| reviewed_by=NULL | pending \| reviewed_by=NULL | Pass |
| IT-07 | Defective return writes maintenance_note | Return Res #1 on Equip #1 as defective | maintenance \| Defect reported during return from Res #1 | maintenance \| Defect reported during return from Res #1 | Pass |
| IT-08 | CSRF check & Login/Register DOM integrity | Valid+forged CSRF; inspect Login.php <form> & register.php scripts | csrf=ok, loginForms=1, deadAppJs=no | csrf=ok, loginForms=1, deadAppJs=no | Pass |

## System & HTTP Endpoint Test Cases

| ID | Test Case | Input | Expected Result | Actual Result | Status |
| :--- | :--- | :--- | :--- | :--- | :--- |
| ST-01 | Unauthenticated guard leaks 0 HTML bytes | GET /approvals.php (no session) | HTTP 302 -> login.php \| bodyBytes=0 | HTTP 302 -> login.php \| bodyBytes=0 | Pass |
| ST-02 | Student POST /Login.php auth & cookie flags | POST /Login.php (student credentials) | HTTP 302 -> catalog.php \| cookieFlags=HttpOnly+Strict | HTTP 302 -> catalog.php \| cookieFlags=HttpOnly+Strict | Pass |
| ST-03 | Role mismatch on POST /Login.php blocked | Student credentials with role="admin" | Blocked with Access Mismatch alert | Blocked with Access Mismatch alert | Pass |
| ST-04 | GET /catalog.php XSS & filter safety | GET /catalog.php?keyword=<script>alert(1)</script> | HTTP 200 \| Reflected XSS escaped | HTTP 200 \| Reflected XSS escaped | Pass |
| ST-05 | Unauthorized CSV export returns HTTP 403 | Student GET /reports.php?export=csv | HTTP 403 \| isHtmlRedirect=no | HTTP 403 \| isHtmlRedirect=no | Pass |
| ST-06 | Admin CSV export & date param sanitization | GET /reports.php?export=csv&start_date=2026-99-99"evil | HTTP 200 \| csv=yes \| sanitizedDisposition=yes \| headerCols=yes | HTTP 200 \| csv=yes \| sanitizedDisposition=yes \| headerCols=yes | Pass |
| ST-07 | Approvals endpoint state & ENUM guard | POST /approvals.php checkout & invalid ENUM on cancelled Res #1 | afterCheckout=cancelled \| afterReturn=cancelled \| httpStatus=302 | afterCheckout=cancelled \| afterReturn=cancelled \| httpStatus=302 | Pass |
| ST-08 | E2E create, PRG flash & cancel lifecycle | POST /reserve.php -> GET /my_bookings.php -> POST cancel_booking | createHttp=302 \| flashSurvived=yes \| cancelledViaApi=yes | createHttp=302 \| flashSurvived=yes \| cancelledViaApi=yes | Pass |
