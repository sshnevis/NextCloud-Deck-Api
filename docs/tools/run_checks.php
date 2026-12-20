<?php
declare(strict_types=1);

/**
 * Runs every automated check on the reference code that lives inside the markdown documents:
 *
 *   1. extracts the code blocks (tools/extract_reference.php) into <repo>/.build/deckbot-check
 *   2. php -l on every PHP file
 *   3. node --check on the JavaScript (skipped when node is not installed)
 *   4. appinfo/info.xml against the Nextcloud app schema (research/nc-stable32/info.xsd)
 *   5. every imported OCP\... / OCA\Deck\... class exists in Nextcloud 30/32/33 and Deck 1.14/1.16/1.17
 *   6. documentation consistency: links and anchors, error codes of 02 thrown in 04, endpoints of 02 routed in 04
 *
 * Usage:  php tools/run_checks.php
 * Exit code is 0 when everything passes, 1 otherwise.
 */

$toolsDir = __DIR__;
$docsDir = dirname($toolsDir);
$repoDir = dirname(dirname($docsDir));
$outDir = $repoDir . '/.build/deckbot-check';
$researchDir = $docsDir . '/research/nc-stable32';

$failures = 0;

function report(bool $ok, string $what, string $detail = ''): void {
	global $failures;
	echo ($ok ? 'ok    ' : 'FAIL  ') . $what . PHP_EOL;
	if ($detail !== '') {
		echo '      ' . str_replace("\n", "\n      ", trim($detail)) . PHP_EOL;
	}
	if (!$ok) {
		$failures++;
	}
}

/** @return array{0: int, 1: string} exit code and combined output */
function run(array $command): array {
	$process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
	if (!is_resource($process)) {
		return [1, 'could not start ' . $command[0]];
	}
	$output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);
	return [proc_close($process), $output];
}

function removeDirectory(string $dir): void {
	if (!is_dir($dir)) {
		return;
	}
	foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $node) {
		$node->isDir() ? rmdir($node->getPathname()) : unlink($node->getPathname());
	}
	rmdir($dir);
}

removeDirectory($outDir);
mkdir($outDir, 0777, true);

echo '1. Extract the reference files from the documents' . PHP_EOL;
[$code, $output] = run([PHP_BINARY, $toolsDir . '/extract_reference.php', $outDir, $docsDir . '/04-module-implementation.md', $docsDir . '/05-admin-settings-page.md']);
report($code === 0, 'extract_reference.php', $output);

echo PHP_EOL . '2. PHP syntax' . PHP_EOL;
$phpFiles = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($outDir, FilesystemIterator::SKIP_DOTS)) as $node) {
	if ($node->isFile() && $node->getExtension() === 'php') {
		$phpFiles[] = $node->getPathname();
	}
}
sort($phpFiles);
$bad = '';
foreach ($phpFiles as $file) {
	[$code, $output] = run([PHP_BINARY, '-l', $file]);
	if ($code !== 0) {
		$bad .= $output . PHP_EOL;
	}
}
report($bad === '', count($phpFiles) . ' PHP files pass php -l', $bad);

echo PHP_EOL . '3. JavaScript syntax' . PHP_EOL;
[$code, $output] = run(['node', '--check', $outDir . '/js/deckbot-admin.js']);
if ($code === 0) {
	echo 'ok    js/deckbot-admin.js passes node --check' . PHP_EOL;
} elseif (stripos($output, 'not recognized') !== false || stripos($output, 'not found') !== false || $code === 127) {
	echo 'skip  node is not installed' . PHP_EOL;
} else {
	report(false, 'node --check', $output);
}

echo PHP_EOL . '4. appinfo/info.xml against the Nextcloud app schema' . PHP_EOL;
libxml_use_internal_errors(true);
$document = new DOMDocument();
$loaded = $document->load($outDir . '/appinfo/info.xml');
$valid = $loaded && $document->schemaValidate($researchDir . '/info.xsd');
$messages = array_map(static fn (LibXMLError $error): string => trim($error->message) . ' (line ' . $error->line . ')', libxml_get_errors());
libxml_clear_errors();
report($valid, 'info.xml is schema valid', implode(PHP_EOL, $messages));

echo PHP_EOL . '5. Imported framework and Deck classes exist in all supported versions' . PHP_EOL;
$command = [PHP_BINARY, $toolsDir . '/check_imports.php', $outDir];
foreach (['stable30', 'stable32', 'stable33'] as $branch) {
	$command[] = 'paths-' . $branch . '=' . $researchDir . '/paths-' . $branch . '.txt';
	$command[] = 'deck-' . $branch . '=' . $researchDir . '/deck-' . $branch . '.txt';
}
[$code, $output] = run($command);
$summary = implode(PHP_EOL, array_filter(explode(PHP_EOL, $output), static fn (string $line): bool => str_contains($line, 'PROBLEM') || str_contains($line, 'imports checked')));
report($code === 0, 'check_imports.php', $summary);

echo PHP_EOL . '6. Documentation consistency (links, anchors, error codes, routes)' . PHP_EOL;
[$code, $output] = run([PHP_BINARY, $toolsDir . '/check_links.php']);
report($code === 0, 'check_links.php', $output);

echo PHP_EOL . ($failures === 0 ? 'ALL CHECKS PASSED' : $failures . ' CHECK(S) FAILED') . PHP_EOL;
exit($failures === 0 ? 0 : 1);
