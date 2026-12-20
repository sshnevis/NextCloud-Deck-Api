<?php
declare(strict_types=1);

/**
 * Extracts the reference files of the deckbot app from the markdown documents.
 *
 * Usage:  php extract_reference.php <output-dir> <doc.md> [<doc.md> ...]
 * Example: php extract_reference.php build 04-module-implementation.md 05-admin-settings-page.md
 *
 * A code block is treated as a file when the nearest heading above it is of the form
 * "#### `path/to/file.ext`" and the block is the first fenced block under that heading.
 */

if ($argc < 3) {
	fwrite(STDERR, "Usage: php extract_reference.php <output-dir> <doc.md> [...]\n");
	exit(1);
}

$outDir = rtrim(str_replace('\\', '/', $argv[1]), '/');
$written = 0;
$headingPattern = '/^#{4,6}\s+`([^`]+\.(?:php|xml|js|css|svg|md))`\s*$/';

for ($i = 2; $i < $argc; $i++) {
	$lines = file($argv[$i], FILE_IGNORE_NEW_LINES);
	if ($lines === false) {
		fwrite(STDERR, "Cannot read {$argv[$i]}\n");
		exit(1);
	}

	$currentPath = null;
	$inBlock = false;
	$buffer = [];

	foreach ($lines as $line) {
		if (!$inBlock) {
			if (preg_match($headingPattern, $line, $match)) {
				$currentPath = $match[1];
			} elseif (str_starts_with($line, '```') && $currentPath !== null) {
				$inBlock = true;
				$buffer = [];
			}
			continue;
		}

		if (str_starts_with($line, '```')) {
			$target = $outDir . '/' . $currentPath;
			if (!is_dir(dirname($target)) && !mkdir(dirname($target), 0777, true)) {
				fwrite(STDERR, "Cannot create directory for $currentPath\n");
				exit(1);
			}
			file_put_contents($target, implode("\n", $buffer) . "\n");
			echo "wrote $currentPath\n";
			$written++;
			$inBlock = false;
			$currentPath = null;
			continue;
		}

		$buffer[] = $line;
	}
}

echo "$written files written to $outDir\n";
