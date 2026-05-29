<?php

$passed = 0;
$failed = 0;

class Expect
{
    private $actual;

    public function __construct($actual)
    {
        $this->actual = $actual;
    }

    public function toBe($expected)
    {
        if ($this->actual !== $expected) {
            throw new Exception(
                "Expected " . var_export($expected, true) . "\n     Got " . var_export($this->actual, true)
            );
        }
    }

    public function toBeNull()
    {
        if ($this->actual !== null) {
            throw new Exception("Expected null, got " . var_export($this->actual, true));
        }
    }

    public function toBeTrue()
    {
        if ($this->actual !== true) {
            throw new Exception("Expected true, got " . var_export($this->actual, true));
        }
    }

    public function toBeFalse()
    {
        if ($this->actual !== false) {
            throw new Exception("Expected false, got " . var_export($this->actual, true));
        }
    }

    public function toContain($needle)
    {
        if (strpos((string) $this->actual, $needle) === false) {
            throw new Exception(
                "Expected string to contain '$needle'\n     Got: " . var_export($this->actual, true)
            );
        }
    }

    public function toHaveCount($count)
    {
        if (count($this->actual) !== $count) {
            throw new Exception("Expected count $count, got " . count($this->actual));
        }
    }
}

function expect($actual)
{
    return new Expect($actual);
}

function test($name, $fn)
{
    global $passed, $failed;
    try {
        $fn();
        echo "\033[32m✓\033[0m $name\n";
        $passed++;
    } catch (InvalidArgumentException $e) {
        echo "\033[31m✗\033[0m $name\n";
        echo "  → " . $e->getMessage() . "\n";
        $failed++;
    } catch (Exception $e) {
        echo "\033[31m✗\033[0m $name — " . get_class($e) . ": " . $e->getMessage() . "\n";
        $failed++;
    }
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
