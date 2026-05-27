<?php
declare(strict_types=1);

require_once __DIR__ . '/../_app_data_/rules.php';

// ─── rules_validate_url ──────────────────────────────────────────────────────

test('rules: validates correct https URL', function () {
    expect(rules_validate_url('https://example.com/path'))->toBeTrue();
});

test('rules: validates correct http URL', function () {
    expect(rules_validate_url('http://example.com'))->toBeTrue();
});

test('rules: rejects relative URL', function () {
    expect(rules_validate_url('/relative/path'))->toBeFalse();
});

test('rules: rejects empty string as URL', function () {
    expect(rules_validate_url(''))->toBeFalse();
});

test('rules: rejects javascript: URL', function () {
    expect(rules_validate_url('javascript:alert(1)'))->toBeFalse();
});

// ─── rules_validate_path ─────────────────────────────────────────────────────

test('rules: validates root path', function () {
    expect(rules_validate_path('/'))->toBeTrue();
});

test('rules: validates nested path', function () {
    expect(rules_validate_path('/products/windows/residential'))->toBeTrue();
});

test('rules: rejects path not starting with slash', function () {
    expect(rules_validate_path('no-slash'))->toBeFalse();
});

test('rules: rejects path with directory traversal', function () {
    expect(rules_validate_path('/../etc/passwd'))->toBeFalse();
});

test('rules: rejects empty path', function () {
    expect(rules_validate_path(''))->toBeFalse();
});

// ─── rules_add ───────────────────────────────────────────────────────────────

test('rules: adds a valid rule', function () {
    $rules = [];
    $result = rules_add($rules, [
        'from'        => ['/old', '/also-old'],
        'to'          => 'https://new.com/page',
        'pass_params' => true,
        'note'        => 'Test note',
    ]);
    expect($result)->toHaveCount(1);
    expect($result[0]['to'])->toBe('https://new.com/page');
    expect($result[0]['pass_params'])->toBeTrue();
    expect(isset($result[0]['id']))->toBeTrue();
});

test('rules: deduplicates "from" paths when adding', function () {
    $result = rules_add([], [
        'from' => ['/dup', '/dup', '/other'],
        'to'   => 'https://new.com/',
    ]);
    expect(count($result[0]['from']))->toBe(2);
});

test('rules: throws on invalid destination URL', function () {
    $threw = false;
    try {
        rules_add([], ['from' => ['/x'], 'to' => 'not-a-url']);
    } catch (InvalidArgumentException $e) {
        $threw = true;
    }
    expect($threw)->toBeTrue();
});

test('rules: throws on missing "from"', function () {
    $threw = false;
    try {
        rules_add([], ['from' => [], 'to' => 'https://new.com/']);
    } catch (InvalidArgumentException $e) {
        $threw = true;
    }
    expect($threw)->toBeTrue();
});

test('rules: strips HTML tags from note', function () {
    $result = rules_add([], [
        'from' => ['/x'],
        'to'   => 'https://new.com/',
        'note' => '<script>alert(1)</script>Clean note',
    ]);
    expect($result[0]['note'])->toBe('Clean note');
});

// ─── rules_delete ────────────────────────────────────────────────────────────

test('rules: deletes rule by id', function () {
    $rules = rules_add([], ['from' => ['/x'], 'to' => 'https://new.com/']);
    $id    = $rules[0]['id'];
    $rules = rules_add($rules, ['from' => ['/y'], 'to' => 'https://new.com/y']);

    $result = rules_delete($rules, $id);
    expect($result)->toHaveCount(1);
    expect($result[0]['from'][0])->toBe('/y');
});

test('rules: delete with unknown id returns unchanged array', function () {
    $rules  = rules_add([], ['from' => ['/x'], 'to' => 'https://new.com/']);
    $result = rules_delete($rules, 'nonexistent-id');
    expect($result)->toHaveCount(1);
});

// ─── rules_update ────────────────────────────────────────────────────────────

test('rules: updates rule destination', function () {
    $rules = rules_add([], ['from' => ['/x'], 'to' => 'https://old.com/']);
    $id    = $rules[0]['id'];

    $updated = rules_update($rules, $id, [
        'from' => ['/x'],
        'to'   => 'https://new.com/updated',
    ]);
    expect($updated[0]['to'])->toBe('https://new.com/updated');
});

test('rules: update throws on invalid destination URL', function () {
    $rules = rules_add([], ['from' => ['/x'], 'to' => 'https://old.com/']);
    $id    = $rules[0]['id'];

    $threw = false;
    try {
        rules_update($rules, $id, ['from' => ['/x'], 'to' => 'bad-url']);
    } catch (InvalidArgumentException $e) {
        $threw = true;
    }
    expect($threw)->toBeTrue();
});

// ─── rules_save / rules_load ─────────────────────────────────────────────────

test('rules: save and load round-trips correctly', function () {
    $tmpFile = sys_get_temp_dir() . '/test_rules_' . uniqid() . '.php';

    $rules = rules_add([], [
        'from'        => ['/a', '/b'],
        'to'          => 'https://example.com/dest',
        'pass_params' => true,
        'note'        => 'Round-trip test',
    ]);

    rules_save($rules, $tmpFile);
    $loaded = rules_load($tmpFile);

    expect($loaded)->toHaveCount(1);
    expect($loaded[0]['to'])->toBe('https://example.com/dest');
    expect($loaded[0]['pass_params'])->toBeTrue();

    unlink($tmpFile);
});

test('rules: load returns empty array when file does not exist', function () {
    $result = rules_load('/nonexistent/path/file.php');
    expect($result)->toBe([]);
});
