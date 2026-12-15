<?php

return [
    'enabled' => env('MCP_ENABLED', false),
    'origin' => rtrim(env('MCP_SERVER_ORIGIN', 'https://mcp.kule.watch'), '/'),
    'redirect_domains' => array_values(array_filter(array_map(trim(...), explode(',', env(
        'MCP_REDIRECT_DOMAINS',
        'https://chatgpt.com,https://claude.ai,https://www.cursor.com,https://cursor.com,http://localhost,http://127.0.0.1'
    ))))),
    'custom_schemes' => array_values(array_filter(array_map(trim(...), explode(',', env('MCP_REDIRECT_SCHEMES', 'cursor'))))),
];
