<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Regression test for sanitize_uri() drop-list hardening in lib/functions.php.
 *
 * Fix: appended backslash, NUL (\0), carriage return (\r), and newline (\n)
 * to the drop-char list. These characters could be used for header injection
 * and path traversal across all callers of sanitize_uri().
 */

$src = file_get_contents(__DIR__ . '/../../../../lib/functions.php');

test('sanitize_uri removes the characters that change a path or a header', function ($uri, $result) {
    expect(sanitize_uri($uri))->toBe($result);
})->with(array(
    'backslash'               => array('/cacti\\host.php', '/cactihost.php'),
    'leading backslash'       => array('/\\example.net', '/example.net'),
    'NUL'                     => array("host.php\0", 'host.php'),
    'line break'              => array("host.php\r\nX-Test: 1", 'host.phpX-Test: 1'),
    'encoded backslash'       => array('/%5Cexample.net', '/%5Cexample.net'),
    'encoded line break'      => array('host.php%0d%0aX-Test: 1', 'host.php%0d%0aX-Test: 1'),
    'encoded ampersand'       => array('/cacti/host.php?filter=R%26D&id=5', '/cacti/host.php?filter=R%26D&id=5'),
    'encoded plus and space'  => array('/cacti/host.php?filter=a%2Bb+c%20d', '/cacti/host.php?filter=a%2Bb+c%20d'),
    'encoded percent sign'    => array('/cacti/host.php?filter=100%25', '/cacti/host.php?filter=100%25'),
    'encoded array parameter' => array('/cacti/host.php?id%5B%5D=5', '/cacti/host.php?id%5B%5D=5'),
    'encoded markup'          => array('/cacti/host.php?filter=%3Cb%3E%27', '/cacti/host.php?filter=%3Cb%3E%27'),
    'a URI without any'       => array('/cacti/host.php?action=edit&id=5', '/cacti/host.php?action=edit&id=5'),
));

test('sanitize_uri drop-char list contains NUL character', function () use ($src) {
    $start = strpos($src, 'function sanitize_uri(');
    expect($start)->not->toBeFalse();

    $body = substr($src, $start, 2000);
    expect($body)->toContain('"\0"');
});

test('sanitize_uri drop-char list contains carriage return', function () use ($src) {
    $start = strpos($src, 'function sanitize_uri(');
    expect($start)->not->toBeFalse();

    $body = substr($src, $start, 2000);
    expect($body)->toContain('"\r"');
});

test('sanitize_uri drop-char list contains newline', function () use ($src) {
    $start = strpos($src, 'function sanitize_uri(');
    expect($start)->not->toBeFalse();

    $body = substr($src, $start, 2000);
    expect($body)->toContain('"\n"');
});

test('sanitize_uri drop-char and drop-replace arrays have equal length', function () use ($src) {
    $start = strpos($src, 'function sanitize_uri(');
    expect($start)->not->toBeFalse();

    $body = substr($src, $start, 2000);

    // Extract match array: find everything between the first ( and the matching );
    $matchStart = strpos($body, '$drop_char_match');
    $matchOpen  = strpos($body, '(', $matchStart);
    $matchClose = strpos($body, ');', $matchOpen);
    $matchInner = substr($body, $matchOpen + 1, $matchClose - $matchOpen - 1);
    $matchCount = substr_count($matchInner, ',') + 1;

    $replaceStart = strpos($body, '$drop_char_replace');
    $replaceOpen  = strpos($body, '(', $replaceStart);
    $replaceClose = strpos($body, ');', $replaceOpen);
    $replaceInner = substr($body, $replaceOpen + 1, $replaceClose - $replaceOpen - 1);
    $replaceCount = substr_count($replaceInner, ',') + 1;

    expect($matchCount)->toBe($replaceCount);
});
