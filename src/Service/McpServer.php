<?php

declare(strict_types=1);

namespace App\Service;

use App\Controller\ApiController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Serveur MCP (Model Context Protocol) — dispatch JSON-RPC 2.0.
 *
 * Implemente le sous-ensemble MCP necessaire a un serveur d'outils stdio :
 * initialize, tools/list, tools/call, ping + notifications (no-op).
 *
 * Cette classe est 100 % logique : aucune ecriture STDIN/STDOUT ici, la
 * commande app:mcp s'occupe des IO (ce qui la rend testable en unite,
 * sans kernel ni processus).
 */
final class McpServer
{
    public const PROTOCOL_VERSION = '2024-11-05';
    public const SERVER_NAME = 'codesearch';
    public const SERVER_VERSION = '0.3.0';

    /**
     * Registry des tools MCP : nom => [description, inputSchema, handler].
     *
     * @var array<string, array{description: string, inputSchema: array<string, mixed>, handler: callable(array<string, mixed>): array<string, mixed>}>
     */
    private array $tools;

    public function __construct(
        private readonly ZoektClient $zoekt,
        private readonly RepoManager $repoManager,
        private readonly Indexer $indexer,
        private readonly ApiController $api,
        private readonly HttpClientInterface $http,
        private readonly TokenPool $tokens,
    ) {
        $this->registerTools();
    }

    /**
     * Traite une ligne (une requete JSON-RPC 2.0, ou un tableau de requetes).
     *
     * @return string|null Reponse JSON (une ligne par reponse), ou null pour
     *                     une notification (aucune reponse attendue).
     */
    public function handle(string $line): ?string
    {
        $line = trim($line);
        if ($line === '') {
            return null;
        }

        $decoded = json_decode($line, true);
        if (!is_array($decoded)) {
            return $this->encode($this->errorResponse(null, self::ERR_PARSE, 'Parse error'));
        }

        // Batch JSON-RPC (tableau de requetes) : une reponse par entree, jointes.
        if ($this->isList($decoded)) {
            $responses = [];
            foreach ($decoded as $item) {
                $response = $this->handleMessage(is_array($item) ? $item : []);
                if ($response !== null) {
                    $responses[] = $response;
                }
            }

            return $responses === [] ? null : $this->encode($responses);
        }

        return $this->encodeOrNull($this->handleMessage($decoded));
    }

    /**
     * Liste des tools MCP (format tools/list du protocole).
     *
     * @return list<array{name: string, description: string, inputSchema: array<string, mixed>}>
     */
    public function toolList(): array
    {
        $list = [];
        foreach ($this->tools as $name => $tool) {
            $list[] = [
                'name' => $name,
                'description' => $tool['description'],
                'inputSchema' => $tool['inputSchema'],
            ];
        }

        return $list;
    }

    // ---------------------------------------------------------------- dispatch JSON-RPC

    private const ERR_PARSE = -32700;
    private const ERR_INVALID = -32600;
    private const ERR_METHOD = -32601;
    private const ERR_PARAMS = -32602;

    /**
     * @param array<array-key, mixed> $message
     *
     * @return array<array-key, mixed>|null null = notification (pas de reponse)
     */
    private function handleMessage(array $message): ?array
    {
        $method = $message['method'] ?? null;
        if (!is_string($method) || $method === '') {
            return $this->errorResponse($message['id'] ?? null, self::ERR_INVALID, 'Invalid Request');
        }

        $isRequest = array_key_exists('id', $message);
        $id = $message['id'] ?? null;
        $params = $message['params'] ?? null;

        return match (strtolower($method)) {
            'initialize' => $this->success($id, $this->initializeResult()),
            'tools/list' => $this->success($id, ['tools' => $this->toolList()]),
            'tools/call' => $this->handleToolsCall($id, is_array($params) ? $params : []),
            'ping' => $this->success($id, (object) []),
            'notifications/initialized', 'initialized', 'notifications/cancelled',
            'notifications/progress', 'cancelled' => null,
            default => $isRequest
                ? $this->errorResponse($id, self::ERR_METHOD, 'Method not found: ' . $method)
                : null,
        };
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<array-key, mixed>
     */
    private function handleToolsCall(mixed $id, array $params): array
    {
        $name = strtolower((string) ($params['name'] ?? ''));
        if ($name === '') {
            return $this->errorResponse($id, self::ERR_PARAMS, 'Missing tool name');
        }
        if (!isset($this->tools[$name])) {
            return $this->errorResponse($id, self::ERR_PARAMS, 'Unknown tool: ' . $name);
        }

        $arguments = $params['arguments'] ?? null;
        if ($arguments !== null && !is_array($arguments)) {
            return $this->errorResponse($id, self::ERR_PARAMS, 'arguments must be an object');
        }

        try {
            /** @var array<string, mixed> $payload */
            $payload = ($this->tools[$name]['handler'])(is_array($arguments) ? $arguments : []);
        } catch (\Throwable $e) {
            // Erreur d'outil : convention MCP -> result avec isError: true.
            return $this->success($id, [
                'content' => [['type' => 'text', 'text' => $e->getMessage()]],
                'isError' => true,
            ]);
        }

        return $this->success($id, [
            'content' => [['type' => 'text', 'text' => $this->encode($payload)]],
        ]);
    }

    /** @return array<string, mixed> */
    private function initializeResult(): array
    {
        return [
            'protocolVersion' => self::PROTOCOL_VERSION,
            'capabilities' => ['tools' => (object) []],
            'serverInfo' => ['name' => self::SERVER_NAME, 'version' => self::SERVER_VERSION],
        ];
    }

    // ---------------------------------------------------------------- helpers JSON-RPC

    /**
     * @param array<string, mixed>|object $result
     *
     * @return array<string, mixed>
     */
    private function success(mixed $id, array|object $result): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    /**
     * @return array<string, mixed>
     */
    private function errorResponse(mixed $id, int $code, string $message): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
    }

    /**
     * @param array<array-key, mixed>|list<array<array-key, mixed>> $payload
     */
    private function encode(array $payload): string
    {
        $json = json_encode($payload, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);

        return is_string($json) ? $json : '{"jsonrpc":"2.0","id":null,"error":{"code":-32603,"message":"Internal error"}}';
    }

    /** @param array<array-key, mixed>|null $payload */
    private function encodeOrNull(?array $payload): ?string
    {
        return $payload === null ? null : $this->encode($payload);
    }

    /**
     * @param array<array-key, mixed> $value
     */
    private function isList(array $value): bool
    {
        return $value === [] || array_is_list($value);
    }

    // ---------------------------------------------------------------- tools MCP

    private function registerTools(): void
    {
        $this->tools = [
            'search' => [
                'description' => 'Recherche plein texte / regex dans les depot indexes (Zoekt).',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'query' => ['type' => 'string', 'description' => 'Recherche Zoekt (texte, regex:, repo:, file:, sym:, ...).'],
                        'num' => ['type' => 'integer', 'description' => 'Nombre max de resultats (1-200).'],
                        'context' => ['type' => 'integer', 'description' => 'Lignes de contexte autour de chaque match (0-10).'],
                    ],
                    'required' => ['query'],
                    'additionalProperties' => false,
                ],
                'handler' => fn (array $args): array => $this->toolSearch($args),
            ],
            'repos' => [
                'description' => 'Liste des depots indexes (nom, url, provider, etat d indexation, fichiers/taille du clone).',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => new \stdClass(),
                    'additionalProperties' => false,
                ],
                'handler' => fn (array $args): array => $this->toolRepos(),
            ],
            'read_file' => [
                'description' => 'Contenu brut d un fichier indexe (via zoekt-webserver /print).',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'repo' => ['type' => 'string', 'description' => 'Nom (slug) du depot.'],
                        'path' => ['type' => 'string', 'description' => 'Chemin du fichier dans le depot.'],
                    ],
                    'required' => ['repo', 'path'],
                    'additionalProperties' => false,
                ],
                'handler' => fn (array $args): array => $this->toolReadFile($args),
            ],
            'search_repos' => [
                'description' => 'Recherche de depots publics GitHub/GitLab (API browse).',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'query' => ['type' => 'string', 'description' => 'Terme de recherche (syntaxe du provider).'],
                        'provider' => ['type' => 'string', 'description' => 'github (defaut) ou gitlab.'],
                    ],
                    'required' => ['query'],
                    'additionalProperties' => false,
                ],
                'handler' => fn (array $args): array => $this->toolSearchRepos($args),
            ],
            'add_repo' => [
                'description' => 'Ajoute un depot git a la configuration puis relance son indexation.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'url' => ['type' => 'string', 'description' => 'URL git du depot (https, git@, ssh, file).'],
                    ],
                    'required' => ['url'],
                    'additionalProperties' => false,
                ],
                'handler' => fn (array $args): array => $this->toolAddRepo($args),
            ],
            'remove_repo' => [
                'description' => 'Retire un depot de la configuration (fichier local) et son clone.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'name' => ['type' => 'string', 'description' => 'Nom (slug) du depot a retirer.'],
                    ],
                    'required' => ['name'],
                    'additionalProperties' => false,
                ],
                'handler' => fn (array $args): array => $this->toolRemoveRepo($args),
            ],
            'health' => [
                'description' => 'Etat du moteur (zoekt health/ready) + nombre de depots configures/indexes.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => new \stdClass(),
                    'additionalProperties' => false,
                ],
                'handler' => fn (array $args): array => $this->toolHealth(),
            ],
        ];
    }

    // ---------------------------------------------------------------- handlers : search / repos / read_file

    /**
     * @param array<string, mixed> $args
     *
     * @return array<array-key, mixed>
     */
    private function toolSearch(array $args): array
    {
        $query = trim((string) ($args['query'] ?? ''));
        if ($query === '') {
            throw new \InvalidArgumentException('Le parametre « query » est requis.');
        }

        $num = isset($args['num']) ? (int) $args['num'] : 50;
        $context = isset($args['context']) ? (int) $args['context'] : 0;

        $result = $this->zoekt->search($query, $num, $context);
        if (!$result['ok']) {
            throw new \RuntimeException((string) ($result['error'] ?? 'Recherche Zoekt en echec.'));
        }

        return ['ok' => true, 'query' => $query, 'data' => $result['data']];
    }

    /** @return array<array-key, mixed> */
    private function toolRepos(): array
    {
        $indexed = [];
        foreach ($this->zoekt->repos() as $repo) {
            $name = strtolower((string) ($repo['name'] ?? ''));
            if ($name !== '') {
                $indexed[$name] = $repo;
            }
        }

        $buildInfo = $this->repoManager->buildInfo();
        /** @var array<string, array<string, mixed>> $builtRepos */
        $builtRepos = is_array($buildInfo['repos'] ?? null) ? $buildInfo['repos'] : [];

        $out = [];
        foreach ($this->repoManager->repos() as $slug => $entry) {
            $stats = $indexed[$slug] ?? null;
            $out[] = [
                'name' => $slug,
                'url' => (string) ($entry['url'] ?? ''),
                'provider' => (string) ($entry['provider'] ?? ''),
                'branch' => $entry['branch'] ?? null,
                'indexed' => $stats !== null,
                'index_timestamp' => $stats === null ? null : ($stats['indextimestamp'] ?? null),
                'index_error' => $stats === null ? null : ($stats['indexerror'] ?? null),
                'commit' => (string) ($builtRepos[$slug]['commit'] ?? ''),
                'clone_exists' => $this->repoManager->cloneExists($slug),
                'clone' => $this->cloneStats($slug),
            ];
        }

        return ['ok' => true, 'count' => count($out), 'repos' => $out];
    }

    /**
     * Taille du clone local (fichiers + octets), null si absent.
     *
     * @return array{files: int, bytes: int}|null
     */
    private function cloneStats(string $slug): ?array
    {
        $dir = $this->repoManager->cloneDir($slug);
        if (!is_dir($dir . '/.git')) {
            return null;
        }

        $files = 0;
        $bytes = 0;
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            /** @var \SplFileInfo $file */
            if ($file->isFile()) {
                ++$files;
                $bytes += $file->getSize();
            }
        }

        return ['files' => $files, 'bytes' => $bytes];
    }

    /**
     * @param array<string, mixed> $args
     *
     * @return array<array-key, mixed>
     */
    private function toolReadFile(array $args): array
    {
        $repo = trim((string) ($args['repo'] ?? ''));
        $path = trim((string) ($args['path'] ?? ''));
        if ($repo === '' || $path === '') {
            throw new \InvalidArgumentException('Les parametres « repo » et « path » sont requis.');
        }

        $content = $this->zoekt->printFile($repo, $path);
        if ($content === null) {
            throw new \RuntimeException(sprintf('Fichier introuvable : %s:%s (Zoekt /print).', $repo, $path));
        }

        return ['ok' => true, 'repo' => $repo, 'path' => $path, 'content' => $content];
    }

    // ---------------------------------------------------------------- handlers : search_repos / add_repo / remove_repo / health

    /**
     * @param array<string, mixed> $args
     *
     * @return array<array-key, mixed>
     */
    private function toolSearchRepos(array $args): array
    {
        $query = trim((string) ($args['query'] ?? ''));
        if ($query === '') {
            throw new \InvalidArgumentException('Le parametre « query » est requis.');
        }

        $provider = strtolower(trim((string) ($args['provider'] ?? 'github'))) ?: 'github';

        // Reutilisation de l'API browse existante (GET /api/browse).
        $request = Request::create('/api/browse', 'GET', ['provider' => $provider, 'q' => $query]);
        // getContent() renvoie string|false ; le browse repond 502 (corps JSON
        // {ok:false,...}) si le provider est injoignable — les deux cas sont
        // absorbes ici, jamais d'exception non geree.
        $body = $this->api->browse($request, $this->http, $this->tokens)->getContent();
        $data = is_string($body) ? json_decode($body, true) : null;
        if (!is_array($data)) {
            throw new \RuntimeException('Reponse inattendue de l API browse.');
        }
        if (($data['ok'] ?? false) !== true) {
            throw new \RuntimeException((string) ($data['error'] ?? 'Recherche de depots en echec.'));
        }

        return [
            'ok' => true,
            'provider' => (string) ($data['provider'] ?? $provider),
            'items' => is_array($data['items'] ?? null) ? $data['items'] : [],
        ];
    }

    /**
     * @param array<string, mixed> $args
     *
     * @return array<array-key, mixed>
     */
    private function toolAddRepo(array $args): array
    {
        $url = trim((string) ($args['url'] ?? ''));
        if ($url === '' || preg_match('#^(https?://|git@|file://|ssh://)#', $url) !== 1) {
            throw new \InvalidArgumentException('URL invalide : attendu https://, git@, ssh:// ou file://.');
        }

        $this->repoManager->addLocalRepo(['url' => $url]);
        $slug = strtolower(RepoManager::slugForUrl($url));

        /** @var array<string, mixed> $entry */
        $entry = $this->repoManager->repo($slug) ?? ['url' => $url, 'slug' => $slug];

        try {
            $result = $this->indexer->buildOne($entry);
        } catch (\Throwable $e) {
            throw new \RuntimeException(sprintf(
                'Depot « %s » ajoute a la configuration, mais indexation impossible : %s',
                $slug,
                $e->getMessage()
            ), $e->getCode(), $e);
        }

        return [
            'ok' => (bool) $result['ok'],
            'slug' => $slug,
            'url' => $url,
            'provider' => (string) ($entry['provider'] ?? RepoManager::providerForUrl($url)),
            'configured' => true,
            'indexed' => (bool) $result['ok'],
            'commit' => (string) $result['commit'],
            'error' => $result['error'],
            'duration_ms' => (int) $result['duration_ms'],
            'cloned' => (bool) $result['cloned'],
        ];
    }

    /**
     * @param array<string, mixed> $args
     *
     * @return array<array-key, mixed>
     */
    private function toolRemoveRepo(array $args): array
    {
        $name = strtolower(trim((string) ($args['name'] ?? '')));
        if ($name === '') {
            throw new \InvalidArgumentException('Le parametre « name » est requis.');
        }
        if (!$this->repoManager->removeLocalRepo($name)) {
            throw new \RuntimeException(sprintf('Depot inconnu : %s (rien retire).', $name));
        }

        $this->repoManager->removeClone($name);
        $removedShards = $this->removeZoektShards($name);

        return ['ok' => true, 'removed' => $name, 'shards_removed' => $removedShards];
    }

    /**
     * Supprime les shards Zoekt d un depot si le format du repertoire d index
     * le permet (fichiers par depot). Retourne le nombre de shards supprimes.
     */
    private function removeZoektShards(string $slug): int
    {
        $indexDir = $this->repoManager->zoektIndexDir();
        if (!is_dir($indexDir)) {
            return 0;
        }

        $removed = 0;
        foreach (scandir($indexDir) ?: [] as $file) {
            if ($file === '.' || $file === '..' || !is_file($indexDir . '/' . $file)) {
                continue;
            }
            if (str_contains(strtolower($file), strtolower($slug))) {
                @unlink($indexDir . '/' . $file);
                ++$removed;
            }
        }

        return $removed;
    }

    /** @return array<array-key, mixed> */
    private function toolHealth(): array
    {
        return [
            'ok' => true,
            'zoekt' => [
                'health' => $this->zoekt->health(),
                'ready' => $this->zoekt->ready(),
                'base_url' => $this->zoekt->baseUrl(),
            ],
            'repos_configured' => count($this->repoManager->repos()),
            'repos_indexed' => count($this->zoekt->repos()),
        ];
    }
}