<?php
declare(strict_types=1);

/**
 * Checks that every OCP\... and OCA\Deck\... class imported by the reference code exists as a file
 * in the given Nextcloud and Deck file trees.
 *
 * Usage: php check_imports.php <src-dir> <label>=<paths-file> [...]
 * Labels: paths-<branch> for Nextcloud trees, deck-<branch> for Deck trees.
 */

$srcDir = rtrim($argv[1], '/');
$trees = [];
foreach (array_slice($argv, 2) as $argument) {
	[$label, $file] = explode('=', $argument, 2);
	$lines = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
	if ($lines === false) {
		fwrite(STDERR, "Cannot read $file\n");
		exit(1);
	}
	$trees[$label] = array_flip(array_map('trim', $lines));
	fwrite(STDERR, "$label: " . count($lines) . " paths\n");
}

$rii = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($srcDir));
$imports = [];
foreach ($rii as $node) {
	if ($node->isFile() && $node->getExtension() === 'php') {
		$code = file_get_contents($node->getPathname());
		if (preg_match_all('/^use\s+([A-Za-z\\\\]+)(?:\s+as\s+\w+)?\s*;/m', $code, $matches)) {
			foreach ($matches[1] as $class) {
				if (str_starts_with($class, 'OCP\\') || str_starts_with($class, 'OCA\\Deck\\')) {
					$imports[$class][] = substr($node->getPathname(), strlen($srcDir) + 1);
				}
			}
		}
	}
}

ksort($imports);
$problems = 0;
foreach ($imports as $class => $files) {
	$isDeck = str_starts_with($class, 'OCA\\Deck\\');
	$relative = str_replace('\\', '/', substr($class, strlen($isDeck ? 'OCA\\Deck\\' : 'OCP\\'))) . '.php';
	$prefix = $isDeck ? 'lib/' : 'lib/public/';
	$status = [];
	foreach ($trees as $label => $paths) {
		if (($isDeck ? 'deck-' : 'paths-') !== substr($label, 0, 6) && ($isDeck ? 'deck-' : 'paths-') !== substr($label, 0, 5)) {
			continue;
		}
		$status[] = (isset($paths[$prefix . $relative]) ? 'ok' : 'MISSING') . '@' . preg_replace('/^(paths|deck)-/', '', $label);
	}
	$line = implode(' ', $status);
	if (str_contains($line, 'MISSING') || $status === []) {
		$problems++;
		echo "PROBLEM  $class  [$line]  in " . implode(', ', array_unique($files)) . PHP_EOL;
	} else {
		echo "ok       $line  $class" . PHP_EOL;
	}
}
echo PHP_EOL . count($imports) . " imports checked, $problems problems" . PHP_EOL;
