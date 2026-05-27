<?php
declare(strict_types=1);

require_once __DIR__ . '/../_app_data_/router.php';

// ─── router_find_rule ────────────────────────────────────────────────────────

test('router: finds exact single-path rule', function () {
    $rules = [
        ['from' => ['/old-page'], 'to' => 'https://new.com/page', 'pass_params' => false],
    ];
    $rule = router_find_rule('/old-page', $rules);
    expect($rule)->toBe($rules[0]);
});

test('router: finds rule when path is one of many "from" entries', function () {
    $rules = [
        ['from' => ['/page-a', '/page-b', '/page-c'], 'to' => 'https://new.com/merged', 'pass_params' => false],
    ];
    expect(router_find_rule('/page-b', $rules))->toBe($rules[0]);
    expect(router_find_rule('/page-c', $rules))->toBe($rules[0]);
});

test('router: returns null when no rule matches', function () {
    $rules = [
        ['from' => ['/known'], 'to' => 'https://new.com/', 'pass_params' => false],
    ];
    expect(router_find_rule('/unknown-path', $rules))->toBeNull();
});

test('router: normalizes trailing slash when matching', function () {
    $rules = [
        ['from' => ['/about/'], 'to' => 'https://new.com/about-us', 'pass_params' => false],
    ];
    expect(router_find_rule('/about', $rules))->toBe($rules[0]);
    expect(router_find_rule('/about/', $rules))->toBe($rules[0]);
});

test('router: returns null for empty rules array', function () {
    expect(router_find_rule('/any', []))->toBeNull();
});

test('router: first matching rule wins', function () {
    $rules = [
        ['from' => ['/page'], 'to' => 'https://new.com/first', 'pass_params' => false],
        ['from' => ['/page'], 'to' => 'https://new.com/second', 'pass_params' => false],
    ];
    $rule = router_find_rule('/page', $rules);
    expect($rule['to'])->toBe('https://new.com/first');
});

// ─── router_build_url ────────────────────────────────────────────────────────

test('router: builds URL without params when pass_params is false', function () {
    $url = router_build_url('https://new.com/page', false, 'foo=bar&baz=1');
    expect($url)->toBe('https://new.com/page');
});

test('router: builds URL without params when query string is empty', function () {
    $url = router_build_url('https://new.com/page', true, '');
    expect($url)->toBe('https://new.com/page');
});

test('router: appends query string with ? when destination has no params', function () {
    $url = router_build_url('https://new.com/page', true, 'utm=email&id=42');
    expect($url)->toBe('https://new.com/page?utm=email&id=42');
});

test('router: appends query string with & when destination already has params', function () {
    $url = router_build_url('https://new.com/page?lang=es', true, 'ref=old');
    expect($url)->toBe('https://new.com/page?lang=es&ref=old');
});
