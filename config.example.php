<?php
// Copy to config.php (project root, OUTSIDE public/) OR use public/install.php.
// Never commit real credentials. Without config.php the app runs a labelled
// SQLite DEMO with fictional sample rank history — do not use demo mode in
// production, and never present sample ranks as live search data.
return [
    'driver'   => 'mysql',
    'host'     => 'localhost',
    'port'     => 3306,
    'database' => 'website_rank_tracker',
    'username' => 'db_user',
    'password' => 'CHANGE_ME',

    // SERP / rank data provider — NOT CONNECTED in this build.
    // No SerpApi / DataForSEO / Google adapter is implemented, and this app
    // never scrapes a search engine. Filling these in does NOT enable
    // retrieval by itself: a provider adapter must be implemented first
    // (see README "Connecting a SERP provider"). Until then, scheduled
    // checks stay honestly "blocked_not_connected" and ranks come only
    // from manual entry / CSV import.
    // 'serp_provider' => 'serpapi',        // e.g. serpapi | dataforseo
    // 'serp_api_key'  => 'CHANGE_ME',      // keep secret, server-side only
];
