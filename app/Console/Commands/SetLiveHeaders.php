<?php

namespace App\Console\Commands;

use App\Upstream\CurlHeaders;
use Illuminate\Console\Command;
use InvalidArgumentException;

class SetLiveHeaders extends Command
{
    protected $signature = 'live:headers
        {--file= : Read the cURL command from this file instead of standard input}
        {--env= : The env file to update (default: .env)}';

    protected $description = 'Turn a request copied as cURL from your browser into the UPSTREAM_LIVE_HEADERS setting';

    public function handle(): int
    {
        $curl = $this->option('file') ? (string) @file_get_contents($this->option('file')) : (string) stream_get_contents(STDIN);

        if (trim($curl) === '') {
            $this->error('Nothing to read. In your browser: DevTools > Network > the api2/v2/users/<username> request > Copy > Copy as cURL (bash).');
            $this->line('Then run: pbpaste | php artisan live:headers');
            return self::FAILURE;
        }

        try {
            $parsed = CurlHeaders::parse($curl);
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }

        if (! preg_match('#^https://onlyfans\.com/api2/#', $parsed['url'])) {
            $this->error('That request is not for onlyfans.com/api2/. Copy the api2/v2/users/<username> request.');
            return self::FAILURE;
        }

        $headers = $parsed['headers'];
        $json = json_encode($headers, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        // the value goes between single quotes in .env, so a single quote inside it would break the file
        if (str_contains($json, "'")) {
            $this->error("A header value contains a single quote, which .env cannot hold. Set UPSTREAM_LIVE_HEADERS by hand.");
            return self::FAILURE;
        }

        $path = $this->option('env') ?: base_path('.env');
        $contents = is_file($path) ? file_get_contents($path) : '';
        $line = "UPSTREAM_LIVE_HEADERS='{$json}'";

        $contents = preg_match('/^UPSTREAM_LIVE_HEADERS=.*$/m', $contents)
            ? preg_replace('/^UPSTREAM_LIVE_HEADERS=.*$/m', addcslashes($line, '\\$'), $contents)
            : rtrim($contents)."\n".$line."\n";

        file_put_contents($path, $contents);

        // only the names are shown: the values are secrets
        $this->info(count($headers).' headers saved to '.basename($path).': '.implode(', ', array_keys($headers)));

        foreach (['sign', 'time'] as $needed) {
            if (! isset($headers[$needed])) {
                $this->warn("No '{$needed}' header in that request. The live call will most likely be refused.");
            }
        }

        $this->line('These headers expire within minutes. Run now: php artisan profiles:fetch madison420ivy --live');
        $this->line('If the live call answers 400 or 403 later, copy a fresh request and run this command again.');

        return self::SUCCESS;
    }
}
