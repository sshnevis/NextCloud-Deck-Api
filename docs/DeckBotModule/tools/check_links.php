<?php
declare(strict_types=1);

/**
 * Consistency checks on the documentation set (run by run_checks.php):
 *   1. every relative link to a file in this folder resolves, and every #anchor matches a heading
 *   2. every error code of the table in 02-bot-api.md section 5 is thrown somewhere in the reference code
 *   3. every bot endpoint of the table in 02-bot-api.md section 2 has a route in routes.php (document 04)
 *
 * Usage:  php check_links.php   (run from any directory)
 */

$dir = __DIR__ . '/..';
$problems = 0;
$counts = ['links' => 0, 'anchors' => 0, 'codes' => 0, 'routes' => 0];

/** GitHub-style heading slug: lower case, punctuation removed, spaces -> hyphens. */
function slug(string $heading): string {
	$heading = trim(preg_replace('/^#+\s+/', '', $heading));
	$heading = preg_replace('/[^\p{L}\p{N}\s_-]+/u', '', $heading);
	return str_replace(' ', '-', strtolower($heading));
}

$docs = glob($dir . '/*.md');
$headings = [];
foreach ($docs as $doc) {
	preg_match_all('/^#{1,6}\s+(.+?)\s*$/m', (string)file_get_contents($doc), $m);
	$headings[basename($doc)] = array_map('slug', $m[1]);
}

// ---- 1. links and anchors
foreach ($docs as $doc) {
	$text = (string)file_get_contents($doc);
	// strip fenced code blocks so that examples are not checked as links
	$text = preg_replace('/```.*?```/s', '', $text);
	$text = preg_replace('/`[^`\n]*`/', '', $text); // inline code, e.g. the Bale Markdown example "[label](url)"
	preg_match_all('/\]\(([^)\s]+)\)/', $text, $m);
	foreach ($m[1] as $link) {
		if (preg_match('#^(https?:|mailto:)#', $link)) {
			continue;
		}
		$counts['links']++;
		[$target, $anchor] = array_pad(explode('#', $link, 2), 2, null);
		$path = $target === '' ? $doc : realpath(dirname($doc) . '/' . $target);
		if ($path === false) {
			echo "  MISSING FILE  " . basename($doc) . " -> $link\n";
			$problems++;
			continue;
		}
		if ($anchor !== null) {
			$counts['anchors']++;
			$file = basename($path);
			if (!isset($headings[$file]) || !in_array($anchor, $headings[$file], true)) {
				echo "  MISSING ANCHOR " . basename($doc) . " -> $link\n";
				$problems++;
			}
		}
	}
}

// ---- 2. error codes
$api = (string)file_get_contents($dir . '/02-bot-api.md');
preg_match('/^## 5\. Errors(.*?)^## 6\./ms', $api, $section);
preg_match_all('/^\| \d{3} \| `([a-z_]+)` \|/m', $section[1] ?? '', $m);
$impl = (string)file_get_contents($dir . '/04-module-implementation.md');
foreach (array_unique($m[1]) as $code) {
	$counts['codes']++;
	if (!str_contains($impl, "'" . $code . "'")) {
		echo "  ERROR CODE NOT THROWN  $code\n";
		$problems++;
	}
}

// ---- 3. bot routes
preg_match('/^## 2\. Endpoints(.*?)^### Rate limits/ms', $api, $section);
preg_match_all('/^\| `(GET|POST)` \| `([^`]+)` \|/m', $section[1] ?? '', $m);
foreach ($m[1] as $i => $verb) {
	$counts['routes']++;
	$url = str_replace('{cardId}', '{cardId}', $m[2][$i]);
	$needle = "'url' => '/api/v1" . $url . "', 'verb' => '" . $verb . "'";
	if (!str_contains($impl, $needle)) {
		echo "  ENDPOINT WITHOUT ROUTE  $verb $url\n";
		$problems++;
	}
}

echo 'check_links.php: ' . $counts['links'] . " links, " . $counts['anchors'] . " anchors, "
	. $counts['codes'] . " error codes, " . $counts['routes'] . " bot endpoints checked, $problems problems\n";
exit($problems === 0 ? 0 : 1);
