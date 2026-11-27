<?php
/*
 * regression tests (no dependency)
 * usage: php tests/run.php
 *   IO_Bit is loaded from vendor/ (composer install) or include_path.
 */

$root = dirname(dirname(__FILE__));
if (is_readable($root.'/vendor/autoload.php')) {
    require_once $root.'/vendor/autoload.php';
}
set_include_path($root.PATH_SEPARATOR.get_include_path());

$failed = 0;
$passed = 0;

function check($name, $expect, $actual) {
    global $failed, $passed;
    if ($expect === $actual) {
        $passed++;
        return;
    }
    $failed++;
    echo "FAIL: $name".PHP_EOL;
    echo "  expect: ".var_export($expect, true).PHP_EOL;
    echo "  actual: ".var_export($actual, true).PHP_EOL;
}

// synthetic ZIP (stored, 2016-10-01 13:17:00)
function localHeader($name, $data, $flag = 0, $csize = null) {
    if (is_null($csize)) {
        $csize = strlen($data);
    }
    return "PK\x03\x04".pack('vvvvvVVVvv', 20, $flag, 0, 0x6a20, 0x4941, crc32($data), $csize, $csize ? strlen($data) : 0, strlen($name), 0).$name.$data;
}

function centralHeader($name, $data, $offset, $flag = 0) {
    return "PK\x01\x02".pack('vvvvvvVVVvvvvvVV', 20, 20, $flag, 0, 0x6a20, 0x4941, crc32($data), strlen($data), strlen($data), strlen($name), 0, 0, 0, 0, 0, $offset).$name;
}

function endOfCentralDirectory($entries, $cdsize, $cdoffset, $comment = '') {
    return "PK\x05\x06".pack('vvvvVVv', 0, 0, $entries, $entries, $cdsize, $cdoffset, strlen($comment)).$comment;
}

// local headers and central directory of the files, then end of central directory
function zip($files, $comment = '', $beforeEnd = '') {
    $locals = '';
    $centrals = '';
    foreach ($files as $name => $data) {
        $centrals .= centralHeader($name, $data, strlen($locals));
        $locals .= localHeader($name, $data);
    }
    return $locals.$centrals.$beforeEnd.endOfCentralDirectory(count($files), strlen($centrals) + strlen($beforeEnd), strlen($locals), $comment);
}

// run php in a child process (for warnings, exit status and STDOUT/STDERR)
function runPHP($args, $stdin, $include_path = null, $cwd = null) {
    global $root;
    $cmd = array(PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'log_errors=0', '-d', 'error_reporting='.E_ALL,
                 '-d', 'include_path='.(is_null($include_path) ? get_include_path() : $include_path));
    $cmd = implode(' ', array_map('escapeshellarg', array_merge($cmd, $args)));
    $proc = proc_open($cmd, array(array('pipe', 'r'), array('pipe', 'w'), array('pipe', 'w')), $pipes, is_null($cwd) ? $root : $cwd);
    fwrite($pipes[0], $stdin);
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $status = proc_close($proc);
    return array($status, $stdout, $stderr);
}

// parse and dump in a child process
function dumpZip($data, $code = '$z->dump();') {
    return runPHP(array('-r', 'require "IO/Zip.php"; $z = new IO_Zip(); $z->parse(stream_get_contents(STDIN)); '.$code), $data);
}

$basic = zip(array('a.txt' => 'hello', 'b.txt' => 'world!'));

/*
 * dumps without warnings (signature counter was a dynamic property)
 */
list($status, $stdout, $stderr) = dumpZip($basic);
check('dump: exit status', 0, $status);
check('dump: no warnings', '', $stderr);
check('dump: local file header #2', true, strpos($stdout, "Local file header #2\n") !== false);
check('dump: central directory #2', true, strpos($stdout, "Central directory structure #2\n") !== false);
check('dump: end of central directory', true, strpos($stdout, "End of central directory record #1\n") !== false);
check('dump: time', true, strpos($stdout, "  LastModTime: 13,17,0\n") !== false);
check('dump: date', true, strpos($stdout, "  LastModDate: 2016,10,1\n") !== false);
check('dump: offsets', true, strpos($stdout, "OffsetPayload:35\nOffsetCentralDirectory:81\n") !== false);
list($status, $stdout, $stderr) = dumpZip($basic, '$z->dump(); $z->dump();');
check('dump twice: no warnings', '', $stderr);
check('dump twice: counter starts at 1', 2, substr_count($stdout, "Local file header #1\n"));

/*
 * ZIP comment is read by ZIPCommentLen (the key was misspelled)
 */
list($status, $stdout, $stderr) = dumpZip(zip(array('a.txt' => 'hello'), 'comment'));
check('comment: no warnings', '', $stderr);
check('comment: data', true, strpos($stdout, "  ZIPComment: comment\n") !== false);
list($status, $stdout, $stderr) = dumpZip(zip(array('a.txt' => 'hello'), 'comment')."trailing", 'echo $z->chunkList[2]["ZIPComment"];');
check('comment: length', 'comment', $stdout);

/*
 * digital signature is read by SizeOfData (getData() had no length)
 */
list($status, $stdout, $stderr) = dumpZip(zip(array('a.txt' => 'hello'), '', "PK\x05\x05".pack('v', 3).'sig'));
check('digital signature: exit status', 0, $status);
check('digital signature: no warnings', '', $stderr);
check('digital signature: data', true, strpos($stdout, "Digital signature #1\n  Signature: PK\x05\x05\n  SizeOfData: 3\n  SignatureData: sig\n") !== false);
check('digital signature: next chunk', true, strpos($stdout, "End of central directory record #1\n") !== false);

echo "passed: $passed, failed: $failed".PHP_EOL;
exit($failed ? 1 : 0);
