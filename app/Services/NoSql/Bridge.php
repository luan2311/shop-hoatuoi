<?php

namespace App\Services\NoSql;

use Illuminate\Support\Facades\Http;
use RuntimeException;

class Bridge
{
    public function call(string $action, array $data = [], int|float $timeout = 7): array
    {
        if ($action === 'neo4j.init') {
            $timeout = 45;
        }
        $response = Http::withToken((string) config('nosql.bridge_token'))
            ->acceptJson()->connectTimeout(min(0.4, $timeout))->timeout($timeout)
            ->post(rtrim(config('nosql.bridge_url'), '/').'/query', compact('action', 'data'));

        if (! $response->successful() || ! is_array($result = $response->json('data'))) {
            throw new RuntimeException('NoSQL bridge operation failed: '.$action.' (HTTP '.$response->status().')');
        }

        return $result;
    }
}
