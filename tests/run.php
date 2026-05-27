<?php
declare(strict_types=1);

$passed = 0;
$failed = 0;

function test(string $name, callable $fn): void {
    global $passed, $failed;
    try {
        $fn();
        echo "\033[32m✓\033[0m $name\n";
        $passed++;
    } catch (AssertionError | InvalidArgumentException $e) {
        echo "\033[31m✗\033[0m $name\n";
        echo "  → " . $e->getMessage() . "\n";
        $failed++;
    } catch (Throwable $e) {
        echo "\033[31m✗\033[0m $name — " . get_class($e) . ": " . $e->getMessage() . "\n";
        $failed++;
    }
}

function expect(mixed $actual): object {
    return new class($actual) {
        public function __construct(private readonly mixed $actual) {}

        public function toBe(mixed $expected): void {
            assert($this->actual === $expected,
                "Expected " . var_export($expected, true) . "\n     Got " . var_export($this->actual, true));
        }

        public function toBeNull(): void {
            assert($this->actual === null,
                "Expected null, got " . var_export($this->actual, true));
        }

        public function toBeTrue(): void {
            assert($this->actual === true,
                "Expected true, got " . var_export($this->actual, true));
        }

        public function toBeFalse(): void {
            assert($this->actual === false,
                "Expected false, got " . var_export($this->actual, true));
        }

        public function toContain(string $needle): void {
            assert(str_contains((string) $this->actual, $needle),
                "Expected string to contain '$needle'\n     Got: " . var_export($this->actual, true));
        }

        public function toHaveCount(int $count): void {
            assert(count($this->actual) === $count,
                "Expected count $count, got " . count($this->actual));
        }
    };
}

// Load test suites
foreach (glob(__DIR__ . '/*Test.php') as $file) {
    require $file;
}

// Summary
echo "\n────────────────────────────────────────\n";
$total = $passed + $failed;
echo "Total: $total  |  \033[32mPassed: $passed\033[0m  |  ";
echo ($failed > 0 ? "\033[31mFailed: $failed\033[0m" : "Failed: 0") . "\n";

exit($failed > 0 ? 1 : 0);
