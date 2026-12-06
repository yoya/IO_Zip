<?php

require_once dirname(__FILE__).'/../IO/Zip.php';

$options = getopt("f:o:");

function usage() {
    fprintf(STDERR, "Usage: php ziprebuild.php -f <zip_file> [-o <offset>] > <output_file>\n");
    fprintf(STDERR, "ex) php ziprebuild.php -f input.zip > output.zip\n");
}

if ((isset($options['f']) === false) || (($options['f'] !== "-") && is_readable($options['f']) === false)) {
    usage();
    exit(1);
}

$filename = $options['f'];
if ($filename === '-')  {
   $filename = 'php://stdin';
}
$offset = isset($options['o']) ? intval($options['o']) : 0;

$zipdata = file_get_contents($filename);
$zip = new IO_Zip();
try {
    ob_start(); // parse() prints a message for an unknown signature
    $zip->parse($zipdata, $offset);
    ob_end_clean();
    $out = $zip->build();
} catch (Exception $e) {
    if (ob_get_level() > 0) {
        ob_end_clean();
    }
    fprintf(STDERR, "%s\n", $e->getMessage());
    exit(1);
}
echo $out;
