<?php

declare(strict_types=1);

// Clés du transport MCP HTTP (POST /mcp) — template versionné, VIDE par défaut.
//
// Default deny : tant qu'aucune clé n'est configurée ici (ou via les variables
// d'environnement MCP_HTTP_KEYS / MCP_HTTP_KEY), POST /mcp répond 403 — le
// transport HTTP MCP est désactivé. Le transport stdio (app:mcp) est
// inchangé : Mono-utilisateur, pas d'auth nécessaire.
//
// Copier en config/mcp-http.local.php (gitignoré) pour des clés réelles :
//
//     return ['mcp_a7d9...', 'mcp_k2f1...'];

return [];