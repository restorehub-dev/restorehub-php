#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Generates src/Resources/*Api.php and src/Generated/Operations.php from spec/openapi.json.
 * Run: php bin/generate.php
 */

$root = dirname(__DIR__);
$spec = json_decode((string) file_get_contents("$root/spec/openapi.json"), true, flags: JSON_THROW_ON_ERROR);

function pascal(string $s): string
{
    return str_replace(' ', '', ucwords((string) preg_replace('/[^A-Za-z0-9]+/', ' ', $s)));
}

function camel(string $s): string
{
    return lcfirst(pascal($s));
}

// Names the path heuristic would otherwise give a numeric suffix.
const OVERRIDES = [
    'GET /servers/{id}/audit-log' => 'listForServer',
    'GET /servers/{id}/blacklist' => 'listForServer',
    'POST /servers/{id}/blacklist' => 'createForServer',
    'DELETE /servers/{id}/blacklist/{blacklistId}' => 'deleteForServer',
    'POST /servers/{id}/members/{memberId}/pull' => 'pullMember',
];

$byTag = [];
$ops = [];
foreach ($spec['paths'] as $path => $item) {
    foreach (['get', 'post', 'put', 'patch', 'delete'] as $verb) {
        if (!isset($item[$verb])) {
            continue;
        }
        $op = $item[$verb];
        $tag = $op['tags'][0] ?? 'Default';
        // v1 paths are relative to the base URL; others (OAuth provider) stay host-relative under /api/
        $rel = str_starts_with($path, '/api/v1/') ? substr($path, strlen('/api/v1')) : $path;
        $segments = array_values(array_filter(explode('/', $rel), fn ($s) => $s !== ''));
        $static = array_values(array_filter($segments, fn ($s) => $s[0] !== '{'));
        // server-scoped and tag-named prefixes are implied by the namespace
        $tagSlug = strtolower((string) preg_replace('/(?<!^)[A-Z]/', '-$0', str_replace(' ', '', $tag)));
        while (count($static) > 1 && in_array($static[0], ['servers', 'api', 'oauth2', $tagSlug], true)) {
            array_shift($static);
        }
        if (count($static) === 1 && in_array($static[0], ['servers', $tagSlug], true)) {
            $static = [];
        }
        $endsWithParam = str_ends_with($rel, '}');
        $rest = pascal(implode(' ', $static));
        if ($endsWithParam && preg_match('/[^s]s$/', $rest)) {
            $rest = substr($rest, 0, -1); // getCampaign, deletePassword
        }
        $hasGet = isset($item['get']);
        $name = match ($verb) {
            'get' => ($endsWithParam ? 'get' : ($rest === '' && str_ends_with($tagSlug, 's') ? 'list' : 'get')) . $rest,
            'post' => ($rest === '' || $hasGet) ? 'create' . $rest : lcfirst($rest),
            'put' => 'update' . $rest,
            'patch' => 'patch' . $rest,
            'delete' => 'delete' . $rest,
        };
        if ($verb === 'get' && !$endsWithParam && $rest !== '' && str_ends_with($rest, 's')) {
            $name = 'list' . $rest;
        }
        $name = OVERRIDES[strtoupper($verb) . ' ' . $rel] ?? $name;
        $pathParams = [];
        $query = [];
        foreach ($op['parameters'] ?? [] as $p) {
            if (($p['in'] ?? '') === 'path') {
                $pathParams[] = $p['name'];
            } elseif (($p['in'] ?? '') === 'query') {
                $query[] = $p['name'];
            }
        }
        preg_match_all('/\{([^}]+)\}/', $path, $m);
        $pathParams = $m[1]; // path order is authoritative
        $byTag[$tag][] = [
            'name' => $name,
            'method' => strtoupper($verb),
            'path' => $rel,
            'summary' => $op['summary'] ?? '',
            'pathParams' => $pathParams,
            'query' => $query,
            'body' => isset($op['requestBody']),
            'multipart' => isset($op['requestBody']['content']['multipart/form-data']),
            'public' => ($op['security'] ?? null) === [],
        ];
    }
}

@mkdir("$root/src/Resources", 0777, true);
@mkdir("$root/src/Generated", 0777, true);
array_map('unlink', glob("$root/src/Resources/*Api.php") ?: []);

$props = [];
ksort($byTag);
foreach ($byTag as $tag => $list) {
    $class = pascal($tag) . 'Api';
    $prop = camel(str_replace('OAuth', 'Oauth', $tag));
    $props[$prop] = $class;
    // de-duplicate method names inside one namespace
    $seen = [];
    foreach ($list as &$o) {
        $base = $o['name'];
        $n = 2;
        while (isset($seen[$o['name']])) {
            $o['name'] = $base . $n++;
        }
        $seen[$o['name']] = true;
    }
    unset($o);

    $methods = '';
    foreach ($list as $o) {
        $args = array_map(fn ($p) => 'string $' . camel($p), $o['pathParams']);
        $doc = ["     * {$o['summary']}", '     *', "     * {$o['method']} /api/v1{$o['path']}"];
        foreach ($o['pathParams'] as $p) {
            $doc[] = '     * @param string $' . camel($p);
        }
        if ($o['query']) {
            $args[] = 'array $query = []';
            $doc[] = '     * @param array<string, mixed> $query ' . implode(', ', $o['query']);
        }
        if ($o['body']) {
            $args[] = '?array $body = null';
            $doc[] = $o['multipart']
                ? '     * @param array<string, string|\\SplFileInfo>|null $body multipart fields; pass files as SplFileInfo'
                : '     * @param array<string, mixed>|null $body';
        }
        $doc[] = '     * @return array<mixed>|null';
        $pathExpr = var_export($o['path'], true);
        $replace = $o['pathParams']
            ? '[' . implode(', ', array_map(fn ($p) => var_export($p, true) . ' => $' . camel($p), $o['pathParams'])) . ']'
            : '[]';
        $q = $o['query'] ? '$query' : '[]';
        $b = ($o['body'] ? '$body' : 'null') . ($o['multipart'] ? ', true' : '');
        $methods .= "\n    /**\n" . implode("\n", $doc) . "\n     */\n"
            . "    public function {$o['name']}(" . implode(', ', $args) . "): ?array\n    {\n"
            . "        return \$this->client->request('{$o['method']}', \$this->client->path($pathExpr, $replace), $q, $b);\n    }\n";
        $ops[] = [$o['method'], $o['path'], $prop, $o['name']];
    }
    file_put_contents("$root/src/Resources/$class.php", "<?php\n\n// Generated by bin/generate.php from spec/openapi.json. Do not edit.\n\ndeclare(strict_types=1);\n\nnamespace RestoreHub\\Resources;\n\nuse RestoreHub\\Client;\n\nfinal class $class\n{\n    public function __construct(private readonly Client \$client)\n    {\n    }\n$methods}\n");
}

$opLines = implode('', array_map(fn ($o) => '        [' . implode(', ', array_map(fn ($v) => var_export($v, true), $o)) . "],\n", $ops));
$propLines = implode('', array_map(fn ($p, $c) => "        '$p' => \\RestoreHub\\Resources\\$c::class,\n", array_keys($props), $props));
file_put_contents("$root/src/Generated/Operations.php", "<?php\n\n// Generated by bin/generate.php from spec/openapi.json. Do not edit.\n\ndeclare(strict_types=1);\n\nnamespace RestoreHub\\Generated;\n\nfinal class Operations\n{\n    /** @var array<string, class-string> */\n    public const RESOURCES = [\n$propLines    ];\n\n    /** @var list<array{string, string, string, string}> [method, path, resource, method name] */\n    public const ALL = [\n$opLines    ];\n}\n");

// keep the @property list on Client in sync
$clientFile = "$root/src/Client.php";
$client = (string) file_get_contents($clientFile);
$doc = implode('', array_map(fn ($p, $c) => " * @property-read Resources\\$c \$$p\n", array_keys($props), $props));
$client = (string) preg_replace('/( \* @generated-properties-start\n).*?( \* @generated-properties-end\n)/s', '$1' . $doc . '$2', $client);
file_put_contents($clientFile, $client);

fwrite(STDOUT, sprintf("Generated %d operations in %d resources\n", count($ops), count($props)));
