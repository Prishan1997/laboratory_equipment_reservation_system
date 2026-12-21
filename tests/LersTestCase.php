<?php
/**
 * Base Test Case Recording Expected vs. Actual Outcomes
 * Laboratory Equipment Reservation System (LERS)
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

abstract class LersTestCase extends TestCase
{
    /** @var array<int, array{suite:string,id:string,title:string,input:string,expected:string,actual:string,status:string}> */
    private static array $recorded = [];

    /**
     * Strictly compare $expected and $actual (value and type) and record the outcome for test-cases.md.
     *
     * @param mixed $expected
     * @param mixed $actual
     */
    protected function check(string $suite, string $id, string $title, string $input, $expected, $actual): void
    {
        $passed = ($expected === $actual);

        self::$recorded[] = [
            'suite'    => $suite,
            'id'       => $id,
            'title'    => $title,
            'input'    => $input,
            'expected' => self::stringify($expected),
            'actual'   => self::stringify($actual),
            'status'   => $passed ? 'Pass' : 'Fail',
        ];

        $this->assertSame($expected, $actual, sprintf('[%s] %s', $id, $title));
    }

    /**
     * @param mixed $val
     */
    private static function stringify($val): string
    {
        if ($val === null) {
            return 'No error (null)';
        }
        if (is_bool($val)) {
            return $val ? 'true' : 'false';
        }
        if (is_scalar($val)) {
            return (string)$val;
        }
        return (string)json_encode($val, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public static function writeMarkdownReport(string $filePath): void
    {
        if (empty(self::$recorded)) {
            return;
        }

        $dir = dirname($filePath);
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }

        $total  = count(self::$recorded);
        $passed = count(array_filter(self::$recorded, static fn(array $r): bool => $r['status'] === 'Pass'));
        $failed = $total - $passed;

        $lines = [
            '# LERS Automated Test Execution Report',
            '',
            'Generated automatically by PHPUnit (`php -c C:\xampp\php\php.ini tools\phpunit.phar --testdox`).',
            '',
            sprintf('- **Run Timestamp:** %s', date('D d M Y, H:i:s')),
            sprintf('- **Runtime:** PHP %s, PHPUnit %s', PHP_VERSION, \PHPUnit\Runner\Version::id()),
            sprintf('- **Summary:** %d cases executed — **%d Passed**, **%d Failed**', $total, $passed, $failed),
            '',
        ];

        foreach (['Unit' => 'Unit Test Cases', 'Integration' => 'Integration & Database Test Cases', 'System' => 'System & HTTP Endpoint Test Cases'] as $suiteKey => $heading) {
            $rows = array_filter(self::$recorded, static fn(array $r): bool => $r['suite'] === $suiteKey);
            if (empty($rows)) {
                continue;
            }
            $lines[] = '## ' . $heading;
            $lines[] = '';
            $lines[] = '| ID | Test Case | Input | Expected Result | Actual Result | Status |';
            $lines[] = '| :--- | :--- | :--- | :--- | :--- | :--- |';
            foreach ($rows as $r) {
                $icon = $r['status'] === 'Pass' ? 'Pass' : 'Fail';
                $lines[] = sprintf(
                    '| %s | %s | %s | %s | %s | %s |',
                    self::escapeMd($r['id']),
                    self::escapeMd($r['title']),
                    self::escapeMd($r['input']),
                    self::escapeMd($r['expected']),
                    self::escapeMd($r['actual']),
                    $icon
                );
            }
            $lines[] = '';
        }

        file_put_contents($filePath, implode("\n", $lines));
    }

    private static function escapeMd(string $s): string
    {
        return str_replace(['|', "\r", "\n"], ['\\|', '', ' '], $s);
    }
}
