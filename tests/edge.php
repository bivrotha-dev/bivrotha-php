<?php
// Router for `php -S`: the fake edge. State lives in files under BV_STATE so each request (a fresh process scope) can see it.
$dir = getenv('BV_STATE');
$raw = file_get_contents('php://input');
$h = array_change_key_case(getallheaders(), CASE_LOWER);
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$fp = fopen("$dir/seen.jsonl", 'a+');
flock($fp, LOCK_EX);
$n = count(file("$dir/seen.jsonl"));
fwrite($fp, json_encode([$path, $h, json_decode($raw, true)]) . "\n");
flock($fp, LOCK_UN);
$upstream = trim((string) @file_get_contents("$dir/upstream.txt"));
if ($upstream) { // live: forward to the real edge and relay its answer
    $fwd = [];
    foreach (['content-type', 'x-bivrotha-property', 'x-bivrotha-secret', 'idempotency-key'] as $k) {
        if (isset($h[$k])) $fwd[] = "$k: {$h[$k]}";
    }
    $fp = fopen($upstream . $path, 'rb', false, stream_context_create(['http' => ['method' => 'POST', 'header' => $fwd, 'content' => $raw, 'ignore_errors' => true]]));
    preg_match('#^HTTP/\S+ (\d{3})#', stream_get_meta_data($fp)['wrapper_data'][0], $m);
    $body = stream_get_contents($fp);
    http_response_code((int) $m[1]);
    echo $body;
    return;
}
http_response_code(json_decode(file_get_contents("$dir/responses.json"), true)[$n]);
echo '{}';
