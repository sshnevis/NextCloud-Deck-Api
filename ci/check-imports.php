<?php
declare(strict_types=1);

/**
 * CI helper for the workflow in .github/workflows/ci.yml.
 *
 * Checks that every OCP\... and OCA\Deck\... class the app imports really exists in the
 * given Nextcloud server tree and Deck app tree. The same idea as
 * docs/tools/check_imports.php, but self-contained: it takes the extracted release
 * archives directly, so it needs no prepared path lists.
 *
 * Usage: php check-imports.php <nextcloud-dir> <deck-dir> <app-lib-dir>
 *   <nextcloud-dir>  extracted Nextcloud server release (OCP\... = lib/public/)
 *   <deck-dir>       extracted Deck app release (OCA\Deck\... = lib/)
 *   <app-lib-dir>    the lib/ folder of this app (OCA\Deckbot\... resolves inside it)
 * Exit code 0 = all imports resolve, 1 = at least one does not.
 */

function collectClasses(string $base, string $prefix): array {
	$classes = [];
	if (!is_dir($base)) {
		fwrite(STDERR, "not a directory: $base\n");
		exit(1);
	}
	$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS));
	foreach ($iterator as $node) {
		if ($node->isFile() && $node->getExtension() === 'php') {
			// path below $base, without .php: OCP classes live in lib/public, Deck in lib
			$relative = substr($node->getPathname(), strlen($base) + 1, -4);
			$classes[$prefix . str_replace('/', '\\', $relative)] = true;
		}
	}
	return $classes;
}

[$_, $nextcloudDir, $deckDir, $appLibDir] = $argv + [null, null, null, null];
if ($nextcloudDir === null || $deckDir === null || $appLibDir === null) {
	fwrite(STDERR, "usage: php check-imports.php <nextcloud-dir> <deck-dir> <app-lib-dir>\n");
	exit(1);
}

// OCP\... classes: lib/public of the server; interfaces such as ISettings sit there too.
$classes = collectClasses(rtrim($nextcloudDir, '/') . '/lib/public', 'OCP\\');
// OCA\Deck\... classes: lib/ of the Deck app.
$classes += collectClasses(rtrim($deckDir, '/') . '/lib', 'OCA\\Deck\\');
// OCA\Deckbot\...: the app itself.
$classes += collectClasses(rtrim($appLibDir, '/'), 'OCA\\Deckbot\\');

$imports = [];
$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($appLibDir, FilesystemIterator::SKIP_DOTS));
foreach ($iterator as $node) {
	if ($node->isFile() && $node->getExtension() === 'php') {
		$code = file_get_contents($node->getPathname());
		if (preg_match_all('/^use\s+([A-Za-z0-9_\\\\]+)(?:\s+as\s+\w+)?\s*;/m', $code, $matches)) {
			foreach ($matches[1] as $class) {
				if (str_starts_with($class, 'OCP\\') || str_starts_with($class, 'OCA\\Deck\\') || str_starts_with($class, 'OCA\\Deckbot\\')) {
					$imports[$class][substr($node->getPathname(), strlen($appLibDir) + 1)] = true;
				}
			}
		}
	}
}

$missing = [];
foreach ($imports as $class => $files) {
	if (!isset($classes[$class])) {
		$missing[$class] = array_keys($files);
	}
}

if ($missing !== []) {
	foreach ($missing as $class => $files) {
		fwrite(STDERR, "MISSING $class\n  imported in: " . implode(', ', $files) . "\n");
	}
	fwrite(STDERR, count($imports) . " imports checked, " . count($missing) . " missing\n");
	exit(1);
}
echo count($imports) . " imports checked, all resolve in Nextcloud + Deck + this app\n";
