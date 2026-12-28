<?php
// The merged video of a download is named after the monitor and handed to tar or
// zip, which run in the export directory. A monitor named "-something" must be
// taken as a file name, not as an option. refs GHSA-72h2
//
// Reads the commands downloadEvents() builds; tar and zip themselves are not run.
//
// Run as: php tests/php/test_export_name_leading_dash.php
$src = file_get_contents(__DIR__.'/../../web/includes/download_functions.php');
$failures = 0;
function check($n, $ok) { global $failures; echo ($ok ? 'ok' : 'FAIL')." - $n\n"; if (!$ok) $failures++; }
check('the merged file is added after --', strpos($src, "\$command .= ' -- '.escapeshellarg(\$mergedFileName)") !== false);
check('no command takes the merged file without --', !preg_match('/\' \'\.escapeshellarg\(\$mergedFileName\)/', $src));
check('the archive is compressed after --', strpos($src, "'gzip -- '.escapeshellarg(\$archive_path)") !== false);
exit($failures ? 1 : 0);
