<?php

declare(strict_types=1);

/** Observe real service responses; named client faults never stand in for server responses. */
function rustfsAssetHandler(string $fault, string $job, string $root, Closure $record, Closure $blockJournal): Closure
{
    return static function ($request, $options, $http) use ($fault, $job, $root, $record, $blockJournal) {
        $name = substr(rawurldecode($request->getUri()->getPath()), strlen('/f25-'.rustfsRunId().'-media/'));
        if (!str_starts_with($name, 'assets/demo/')) throw new LogicException('Unexpected asset target');
        $method = $request->getMethod();
        $condition = $request->getHeaderLine('If-Match');
        $create = $request->getHeaderLine('If-None-Match');
        $range = $request->getHeaderLine('Range');
        $pointer = $name === 'assets/demo/current.json' && $method === 'PUT';
        $record(compact('name', 'method', 'condition', 'create', 'range') + ['failure' => false,
            'bytes' => (int) $request->getHeaderLine('Content-Length')]);
        if ($pointer && $fault === 'race') {
            touch($job.'/ready');
            $until = microtime(true) + 30;
            while (!is_file($root.'/release')) {
                if (microtime(true) > $until) throw new LogicException('Race barrier expired');
                usleep(10000);
            }
        }
        return $http($request, $options)->then(static function ($response) use ($record, $name, $method, $pointer, $fault, $blockJournal) {
            $status = $response->getStatusCode();
            $record(['response' => $method, 'name' => $name, 'http' => $status, 'etag' => $response->getHeaderLine('ETag'),
                'version' => $response->getHeaderLine('x-amz-version-id')]);
            if ($pointer && $status >= 200 && $status < 300) {
                if ($fault === 'save-after-pointer') $blockJournal();
                if ($fault === 'lost') {
                    return new GuzzleHttp\Promise\RejectedPromise(['connection_error' => true,
                        'exception' => new RuntimeException('Test client dropped a successful pointer response')]);
                }
            }
            return $response;
        });
    };
}
