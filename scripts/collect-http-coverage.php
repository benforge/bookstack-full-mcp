<?php

declare(strict_types=1);

$reports = getenv('BSFM_HTTP_COVERAGE');
if ($reports === false || $reports === '' || ! is_dir($reports)) {
    throw new RuntimeException('HTTP coverage requires a report directory.');
}

pcov\start();

register_shutdown_function(static function () use ($reports): void {
    pcov\stop();
    $coverage = [];
    foreach (pcov\collect() as $file => $lines) {
        if (! is_array($lines) || preg_match('~/(?:modules|build)/bookstack-full-mcp/src/(.+\.php)$~D', $file, $match) !== 1) {
            continue;
        }

        $hash = hash_file('sha256', $file);
        if ($hash === false) {
            throw new RuntimeException("Cannot hash HTTP coverage source: $file");
        }

        $coverage[$match[1]] = [
            'sha256' => $hash,
            'lines' => array_keys(array_filter($lines, static fn (mixed $hit): bool => is_int($hit) && $hit > 0)),
        ];
    }

    if ($coverage === []) {
        return;
    }

    $output = $reports . '/http-' . bin2hex(random_bytes(12));
    $json = json_encode($coverage, JSON_THROW_ON_ERROR);
    if (file_put_contents($output, $json) !== strlen($json)) {
        throw new RuntimeException('Cannot write the HTTP coverage report.');
    }
});
