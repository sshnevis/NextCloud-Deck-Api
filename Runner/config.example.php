<?php
// Template for Runner/config.php. Copy it to config.php (git-ignored) and fill in real values.
// deploy/smoke/write-runner-config.sh writes config.php from .secrets/server.env and a new bot token.

// Base URL of the Nextcloud installation, without a trailing slash.
define('NEXTCLOUD_BASE_URL', 'https://cloud.example.com');

// Bot token created in Settings -> Administration -> Deck Bot API (40 characters, shown once).
define('BOT_TOKEN', 'PASTE-BOT-TOKEN');

// Bale user id that is entered in the profile field "X (formerly Twitter)" of the test account.
define('TEST_BALE_ID', '912345678');
