<?php
use OCA\Deckbot\AppInfo\Application;
?>

<div id="<?php p(Application::APP_ID); ?>-admin" class="section"
     data-endpoints="<?php p(json_encode($_['endpoints'] ?? [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)); ?>"></div>
