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

/*
 * data descriptor (general purpose flag bit 3) after the file data
 */
// local file header with the sizes only in the data descriptor
function descriptorZip($files, $signature = "PK\x07\x08", $headerHasSize = false) {
    $locals = '';
    $centrals = '';
    foreach ($files as $name => $data) {
        $centrals .= centralHeader($name, $data, strlen($locals), 8);
        $size = $headerHasSize ? strlen($data) : 0;
        $locals .= "PK\x03\x04".pack('vvvvvVVVvv', 20, 8, 0, 0x6a20, 0x4941, 0, $size, $size, strlen($name), 0).$name.$data;
        $locals .= $signature.pack('VVV', crc32($data), strlen($data), strlen($data));
    }
    return $locals.$centrals.endOfCentralDirectory(count($files), strlen($centrals), strlen($locals));
}
$crc = sprintf('%u', crc32('hello'));
list($status, $stdout, $stderr) = dumpZip(descriptorZip(array('a.txt' => 'hello', 'b/' => '', 'c.txt' => "xPK\x07\x08yz")));
check('descriptor: no warnings', '', $stderr);
check('descriptor: no unknown', false, strpos($stdout, "Unknown"));
check('descriptor: local file header #3', true, strpos($stdout, "Local file header #3\n") !== false);
check('descriptor: central directory #3', true, strpos($stdout, "Central directory structure #3\n") !== false);
check('descriptor: end of central directory', true, strpos($stdout, "End of central directory record #1\n") !== false);
check('descriptor: values', true, strpos($stdout, "  FileName: a.txt\n  DataDescriptor: $crc,5,5\n") !== false);
check('descriptor: empty data', true, strpos($stdout, "  FileName: b/\n  DataDescriptor: 0,0,0\n") !== false);
check('descriptor: signature in data', true, strpos($stdout, "  FileName: c.txt\n  DataDescriptor: ".sprintf('%u', crc32("xPK\x07\x08yz")).",7,7\n") !== false);
check('descriptor: offsets', true, strpos($stdout, "OffsetPayload:35\nOffsetCentralDirectory:162\n") !== false);
list($status, $stdout, $stderr) = dumpZip(descriptorZip(array('a.txt' => 'hello'), '', true), 'echo json_encode($z->chunkList[0]["DataDescriptor"]), " ", count($z->chunkList);');
check('descriptor without signature', '{"CRC32":'.$crc.',"CompressSize":5,"UncompressSize":5} 3', $stdout);

/*
 * parse() again on the same object takes the offsets of the new data
 */
list($status, $stdout, $stderr) = dumpZip($basic, '$z->parse(base64_decode("'.base64_encode(zip(array('long_name.txt' => 'x'))).'")); echo $z->offsetOfPayload, ",", $z->offsetOfCentralDirectory, ",", count($z->chunkList);');
check('parse twice: offsets', '43,44,3', $stdout);

/*
 * zipdump.php: usage and parse errors
 */
list($status, $stdout, $stderr) = runPHP(array('sample/zipdump.php'), '');
check('zipdump no argument: exit status', 1, $status);
check('zipdump no argument: usage', 0, strpos($stderr, "Usage: php zipdump.php -f <zip_file>"));
list($status, $stdout, $stderr) = runPHP(array('sample/zipdump.php', '-f', '-'), substr($basic, 0, 20));
check('zipdump truncated: exit status', 1, $status);
check('zipdump truncated: message', "getUI32LE: 20 < 18 + 4\n", $stderr);
list($status, $stdout, $stderr) = runPHP(array('sample/zipdump.php', '-f', '-'), $basic);
check('zipdump: exit status', 0, $status);
check('zipdump: output', true, strpos($stdout, "End of central directory record #1\n") !== false);

/*
 * Composer install: IO_Bit from vendor/autoload.php, repo not on include_path
 */
$proj = sys_get_temp_dir().'/iozip_'.getmypid();
@mkdir($proj.'/vendor', 0777, true);
$bitdir = dirname(dirname(stream_resolve_include_path('IO/Bit.php')));
file_put_contents($proj.'/vendor/autoload.php', '<?php
spl_autoload_register(function ($class) {
    foreach ('.var_export(array($bitdir, $root), true).' as $dir) {
        $file = $dir."/".str_replace("_", "/", $class).".php";
        if (is_readable($file)) { require_once $file; return; }
    }
});
');
file_put_contents($proj.'/test.zip', $basic);
list($status, $stdout, $stderr) = runPHP(array($root.'/sample/zipdump.php', '-f', 'test.zip'), '', '.', $proj);
check('composer: sample exit status', 0, $status);
check('composer: sample output', true, strpos($stdout, "End of central directory record #1\n") !== false);
list($status, $stdout, $stderr) = runPHP(array('-r', 'require "vendor/autoload.php"; $z = new IO_Zip(); $z->parse(file_get_contents("test.zip")); echo count($z->chunkList);'), '', '.', $proj);
check('composer: autoload', '5', $stdout);
unlink($proj.'/test.zip');
unlink($proj.'/vendor/autoload.php');
rmdir($proj.'/vendor');
rmdir($proj);

/*
 * zipdump.php outside the repository top, without the repository on include_path
 */
list($status, $stdout, $stderr) = runPHP(array($root.'/sample/zipdump.php', '-f', '-'), $basic, $bitdir, sys_get_temp_dir());
check('zipdump other directory: exit status', 0, $status);
check('zipdump other directory: no warnings', '', $stderr);

/*
 * test data (tests/data/, generated by tests/data/make.php)
 *   parsed in this process; any PHP warning/notice counts as a failure
 */
require_once 'IO/Zip.php';
set_error_handler(function($errno, $errstr, $errfile, $errline) {
    global $failed;
    $failed++;
    echo "FAIL: PHP error: $errstr ($errfile:$errline)".PHP_EOL;
    return true;
});
function data($name) {
    return file_get_contents(dirname(__FILE__).'/data/'.$name);
}
// parse, return array(IO_Zip, stdout of parse)
function parsed($name, $offset = 0) {
    $z = new IO_Zip();
    ob_start();
    $z->parse(data($name), $offset);
    return array($z, ob_get_clean());
}
function dumped($z) {
    ob_start();
    $z->dump();
    return ob_get_clean();
}
function T($h, $m, $s) { return array('Hour' => $h, 'Minute' => $m, 'Second' => $s); }
function D($y, $m, $d) { return array('Year' => $y, 'Month' => $m, 'Day' => $d); }
function L($need, $flag, $method, $time, $date, $crc, $csize, $usize, $name, $extra = '') {
    $c = array('Signature' => "PK\x03\x04", 'VersionNeeded' => $need, 'GeneralFlag' => $flag,
               'CompressionMethod' => $method, 'LastModTime' => $time, 'LastModDate' => $date,
               'CRC32' => $crc, 'CompressSize' => $csize, 'UncompressSize' => $usize,
               'FileNameLen' => strlen($name), 'ExtraLen' => strlen($extra));
    if (strlen($name))  { $c['FileName'] = $name; }
    if (strlen($extra)) { $c['Extra'] = $extra; }
    return $c;
}
function C($made, $need, $flag, $method, $time, $date, $crc, $csize, $usize, $name,
           $extra, $comment, $iattr, $eattr, $offset) {
    $c = array('Signature' => "PK\x01\x02", 'VersionMadeBy' => $made, 'VersionNeeded' => $need,
               'GeneralFlag' => $flag, 'CompressionMethod' => $method,
               'LastModTime' => $time, 'LastModDate' => $date,
               'CRC32' => $crc, 'CompressSize' => $csize, 'UncompressSize' => $usize,
               'FileNameLen' => strlen($name), 'ExtraLen' => strlen($extra),
               'FileCommentLen' => strlen($comment), 'DiskNumberStart' => 0,
               'InternalFileAttr' => $iattr, 'ExternalFileAttr' => $eattr,
               'RelativeOffsetOfLocalHeader' => $offset);
    if (strlen($name))    { $c['FileName'] = $name; }
    if (strlen($extra))   { $c['Extra'] = $extra; }
    if (strlen($comment)) { $c['FileComment'] = $comment; }
    return $c;
}
function E($entries, $cdsize, $cdoffset, $comment = '') {
    $c = array('Signature' => "PK\x05\x06", 'NumOfDisk' => 0, 'NumOfDiskWithStartCentralDirectory' => 0,
               'TotalNumOfEntriesOnDisk' => $entries, 'TotalNumOfEntries' => $entries,
               'SizeOfCentralDirectory' => $cdsize, 'StartOffsetCentralDirectory' => $cdoffset,
               'ZIPCommentLen' => strlen($comment));
    if (strlen($comment)) { $c['ZIPComment'] = $comment; }
    return $c;
}
$t0 = T(12, 34, 56);
$d0 = D(2026, 11, 27);
$ut = "UT\x05\x00\x01".pack('V', 0x12345678);
$crcHello = crc32("hello\n");
$crcWorld = crc32('world');
$basicChunks = array(
    L(10, 0, 0, $t0, $d0, $crcHello, 6, 6, 'hello.txt'),
    L(20, 0, 8, T(0, 0, 0), D(1980, 1, 1), $crcWorld, 10, 5, 'world.txt', $ut),
    C(798, 10, 0, 0, $t0, $d0, $crcHello, 6, 6, 'hello.txt', '', 'first', 1, 0x81a40000, 0),
    C(798, 20, 0, 8, T(0, 0, 0), D(1980, 1, 1), $crcWorld, 10, 5, 'world.txt', $ut, '', 0, 0, 45),
    E(2, 124, 103, 'zip comment'),
);

// basic: stored and deflated files, extra fields, file comment, ZIP comment
list($z, $out) = parsed('basic.zip');
check('basic: no output', '', $out);
check('basic: chunk count', 5, count($z->chunkList));
foreach ($basicChunks as $i => $c) {
    check("basic: chunk $i", $c, $z->chunkList[$i]);
}
check('basic: offsetOfPayload', 39, $z->offsetOfPayload);
check('basic: offsetOfCentralDirectory', 103, $z->offsetOfCentralDirectory);

// stub before the archive
list($z, $out) = parsed('stub.zip', 8);
check('stub offset 8: chunks', $basicChunks, $z->chunkList);
check('stub offset 8: offsets', array(47, 111), array($z->offsetOfPayload, $z->offsetOfCentralDirectory));
list($z, $out) = parsed('stub.zip');
check('stub offset 0: unknown', "Unknown: 4d5a7374 :MZst\n", $out);
check('stub offset 0: chunks', array(array('Signature' => 'MZst')), $z->chunkList);

// empty archive
list($z, $out) = parsed('empty.zip');
check('empty: chunks', array(E(0, 0, 0)), $z->chunkList);
check('empty: offsets', array(null, null), array($z->offsetOfPayload, $z->offsetOfCentralDirectory));

// directory entry and DOS date/time limits
list($z, $out) = parsed('dir.zip');
$tMax = T(23, 59, 58);
$dMax = D(2107, 12, 31);
check('dir: chunks', array(
    L(10, 0, 0, $tMax, $dMax, 0, 0, 0, 'dir/'),
    L(10, 0, 0, $t0, $d0, crc32('x'), 1, 1, 'dir/f.txt'),
    C(798, 10, 0, 0, $tMax, $dMax, 0, 0, 0, 'dir/', '', '', 0, 0x41ed0010, 0),
    C(798, 10, 0, 0, $t0, $d0, crc32('x'), 1, 1, 'dir/f.txt', '', '', 0, 0, 34),
    E(2, 105, 74)), $z->chunkList);
check('dir: offsetOfPayload skips empty data', 73, $z->offsetOfPayload);
check('dir: offsetOfCentralDirectory', 74, $z->offsetOfCentralDirectory);

// data descriptors
list($z, $out) = parsed('descriptor.zip');
$a = L(10, 8, 0, $t0, $d0, 0, 0, 0, 'a.txt');
$a['DataDescriptor'] = array('CRC32' => crc32('hello'), 'CompressSize' => 5, 'UncompressSize' => 5);
$b = L(10, 8, 0, $t0, $d0, crc32('abc'), 3, 3, 'b.txt');
$b['DataDescriptor'] = array('CRC32' => crc32('abc'), 'CompressSize' => 3, 'UncompressSize' => 3);
check('descriptor: chunks', array($a, $b,
    C(798, 10, 8, 0, $t0, $d0, crc32('hello'), 5, 5, 'a.txt', '', '', 0, 0, 0),
    C(798, 10, 8, 0, $t0, $d0, crc32('abc'), 3, 3, 'b.txt', '', '', 0, 0, 56),
    E(2, 102, 106)), $z->chunkList);
check('descriptor: offsets', array(35, 106), array($z->offsetOfPayload, $z->offsetOfCentralDirectory));

// archive extra data record and digital signature
list($z, $out) = parsed('records.zip');
$records = array(
    L(10, 0, 0, $t0, $d0, crc32('1'), 1, 1, 'a'),
    array('Signature' => "PK\x06\x08", 'ExtraFieldLength' => 4, 'ExtraFieldData' => 'EXTR'),
    C(798, 10, 0, 0, $t0, $d0, crc32('1'), 1, 1, 'a', '', '', 0, 0, 0),
    array('Signature' => "PK\x05\x05", 'SizeOfData' => 3, 'SignatureData' => 'sig'),
    E(1, 56, 44));
check('records: chunks', $records, $z->chunkList);
check('records: offsets', array(31, 44), array($z->offsetOfPayload, $z->offsetOfCentralDirectory));

// Zip64 end of central directory record and locator
list($z, $out) = parsed('zip64.zip');
check('zip64: no output', '', $out);
check('zip64: chunks', array($records[0], $records[2],
    array('Signature' => "PK\x06\x06", 'SizeOfRecord' => 44, 'VersionMadeBy' => 45, 'VersionNeeded' => 45,
          'NumOfDisk' => 0, 'NumOfDiskWithStartCentralDirectory' => 0,
          'TotalNumOfEntriesOnDisk' => 1, 'TotalNumOfEntries' => 1,
          'SizeOfCentralDirectory' => 47, 'StartOffsetCentralDirectory' => 32),
    array('Signature' => "PK\x06\x07", 'NumOfDiskWithStartZip64EndOfCentralDirectory' => 0,
          'OffsetZip64EndOfCentralDirectory' => 79, 'TotalNumOfDisks' => 1),
    E(1, 47, 32)), $z->chunkList);

// Zip64 local file header: the data size is in the extra field
list($z, $out) = parsed('zip64local.zip');
check('zip64 local: no output', '', $out);
check('zip64 local: chunk count', 3, count($z->chunkList));
check('zip64 local: CompressSize as in the header', 0xffffffff, $z->chunkList[0]['CompressSize']);
check('zip64 local: data', 'hello', $z->chunkInfoList[0]['Data']);

// Zip64 data descriptor: 8 byte sizes
list($z, $out) = parsed('zip64desc.zip');
check('zip64 descriptor: no output', '', $out);
check('zip64 descriptor: chunk count', 5, count($z->chunkList));
check('zip64 descriptor: values', array(
    array('CRC32' => crc32('hello'), 'CompressSize' => 5, 'UncompressSize' => 5),
    array('CRC32' => crc32('abc'), 'CompressSize' => 3, 'UncompressSize' => 3)),
    array($z->chunkList[0]['DataDescriptor'], $z->chunkList[1]['DataDescriptor']));
check('zip64 descriptor: data', array('hello', 'abc'),
    array($z->chunkInfoList[0]['Data'], $z->chunkInfoList[1]['Data']));

// broken Zip64 sizes (a size near 2^64 must not move the read position back)
function parseError($data) {
    try {
        ob_start();
        $z = new IO_Zip();
        $z->parse($data);
    } catch (IO_Bit_Exception $e) {
        return $e->getMessage();
    } finally {
        ob_end_clean();
    }
    return null;
}
foreach (array("\x00\x01\x00\x00\x00\x00\x00\x00", "\xff\xff\xff\xff\xff\xff\xff\xff") as $i => $size) {
    $d = data('zip64local.zip');
    check("zip64 local: broken size $i", 0,
          strpos((string) parseError(substr_replace($d, $size, 30 + 5 + 12, 8)), 'parse: Zip64 compressed size'));
    $d = data('zip64.zip');
    check("zip64 record: broken size $i", true,
          ! is_null(parseError(substr_replace($d, $size, 79 + 4, 8))));
}
check('zip64 record: too small', 'parse: too small Zip64 end of central directory record: 43',
      parseError(substr_replace(data('zip64.zip'), pack('V', 43), 79 + 4, 4)));
list($z, $out) = parsed('unknown.zip');
check('unknown: message', "Unknown: 504b0909 :PK\x09\x09\n", $out);
check('unknown: chunks', array($records[0], array('Signature' => "PK\x09\x09")), $z->chunkList);
check('unknown: offsets', array(31, null), array($z->offsetOfPayload, $z->offsetOfCentralDirectory));

// truncated input
foreach (array('truncated.zip' => 'getData: 150 < 149 + 9', 'no_eocd.zip' => 'getData: 227 < 227 + 4') as $file => $msg) {
    $e = null;
    try {
        parsed($file);
    } catch (IO_Bit_Exception $e) {
    }
    check("$file: IO_Bit_Exception", $msg, $e ? $e->getMessage() : null);
}
// every truncation of the valid files throws or stops at an unknown signature (child, time limit)
$valid = array('basic.zip', 'empty.zip', 'dir.zip', 'descriptor.zip', 'records.zip', 'zip64.zip', 'zip64local.zip', 'zip64desc.zip');
$code = 'require "IO/Zip.php"; $r = array(); foreach (array_slice($argv, 1) as $f) { $data = file_get_contents($f); '.
        'for ($len = 0; $len < strlen($data); $len++) { $z = new IO_Zip(); ob_start(); '.
        'try { $z->parse(substr($data, 0, $len)); $last = end($z->chunkList); '.
        '$k = ($last["Signature"] === "PK\x05\x06") ? "complete" : "unknown"; } catch (IO_Bit_Exception $e) { $k = "exception"; } '.
        'ob_end_clean(); $r[$k] = (isset($r[$k]) ? $r[$k] : 0) + 1; } } ksort($r); echo json_encode($r);';
$files = array();
$total = 0;
foreach ($valid as $file) {
    $files[] = "tests/data/$file";
    $total += strlen(data($file));
}
list($status, $stdout, $stderr) = runPHP(array_merge(array('-d', 'max_execution_time=60', '-r', $code, '--'), $files), '');
check('truncations: no warnings', '', $stderr);
$r = json_decode($stdout, true);
check('truncations: none complete', false, isset($r['complete']));
check('truncations: all counted', $total, is_array($r) ? array_sum($r) : null);

/*
 * dump
 */
list($z, $out) = parsed('records.zip');
$crc1 = sprintf('%u', crc32('1'));
check('dump records.zip', "Local file header #1
  Signature: PK\x03\x04
  VersionNeeded: 10
  GeneralFlag: 0
  CompressionMethod: 0
  LastModTime: 12,34,56
  LastModDate: 2026,11,27
  CRC32: $crc1
  CompressSize: 1
  UncompressSize: 1
  FileNameLen: 1
  ExtraLen: 0
  FileName: a
Archive extra data record #1
  Signature: PK\x06\x08
  ExtraFieldLength: 4
  ExtraFieldData: EXTR
Central directory structure #1
  Signature: PK\x01\x02
  VersionMadeBy: 798
  VersionNeeded: 10
  GeneralFlag: 0
  CompressionMethod: 0
  LastModTime: 12,34,56
  LastModDate: 2026,11,27
  CRC32: $crc1
  CompressSize: 1
  UncompressSize: 1
  FileNameLen: 1
  ExtraLen: 0
  FileCommentLen: 0
  DiskNumberStart: 0
  InternalFileAttr: 0
  ExternalFileAttr: 0
  RelativeOffsetOfLocalHeader: 0
  FileName: a
Digital signature #1
  Signature: PK\x05\x05
  SizeOfData: 3
  SignatureData: sig
End of central directory record #1
  Signature: PK\x05\x06
  NumOfDisk: 0
  NumOfDiskWithStartCentralDirectory: 0
  TotalNumOfEntriesOnDisk: 1
  TotalNumOfEntries: 1
  SizeOfCentralDirectory: 56
  StartOffsetCentralDirectory: 44
  ZIPCommentLen: 0
OffsetPayload:31
OffsetCentralDirectory:44
", dumped($z));
list($z, $out) = parsed('basic.zip');
$d = dumped($z);
check('dump basic: numbering', true, strpos($d, "Local file header #2\n") !== false && strpos($d, "Central directory structure #2\n") !== false);
check('dump basic: extra', true, strpos($d, "  ExtraLen: 9\n  FileName: world.txt\n  Extra: $ut\n") !== false);
check('dump basic: file comment', true, strpos($d, "  FileName: hello.txt\n  FileComment: first\n") !== false);
check('dump basic: date min', true, strpos($d, "  LastModTime: 0,0,0\n  LastModDate: 1980,1,1\n") !== false);
check('dump basic: ZIP comment', true, strpos($d, "  ZIPCommentLen: 11\n  ZIPComment: zip comment\nOffsetPayload:39\nOffsetCentralDirectory:103\n") !== false);
list($z, $out) = parsed('descriptor.zip');
check('dump descriptor', true, strpos(dumped($z), "  FileName: b.txt\n  DataDescriptor: ".sprintf('%u', crc32('abc')).",3,3\n") !== false);
list($z, $out) = parsed('empty.zip');
$tail = "OffsetPayload:\nOffsetCentralDirectory:\n";
check('dump empty: offsets', $tail, substr(dumped($z), -strlen($tail)));
list($z, $out) = parsed('zip64.zip');
check('dump zip64 record', true, strpos(dumped($z), "Zip64 end of central directory record #1\n  Signature: PK\x06\x06\n  SizeOfRecord: 44\n  VersionMadeBy: 45\n") !== false);
check('dump zip64 locator', true, strpos(dumped($z), "  OffsetZip64EndOfCentralDirectory: 79\n  TotalNumOfDisks: 1\nEnd of central directory record #1\n") !== false);
check('signatureName', array('Local file header', 'Central directory structure', 'End of central directory record',
                             'Digital signature', 'Archive extra data record', 'Zip64 end of central directory locator'),
      array_map(array('IO_Zip', 'signatureName'), array("PK\x03\x04", "PK\x01\x02", "PK\x05\x06", "PK\x05\x05", "PK\x06\x08", "PK\x06\x07")));
check('signatureName unknown', 'Unknown Signature', IO_Zip::signatureName('JUNK'));

/*
 * zipdump.php on the test data
 */
foreach (array('basic.zip', 'empty.zip', 'dir.zip', 'descriptor.zip', 'records.zip', 'zip64.zip', 'unknown.zip') as $file) {
    list($status, $stdout, $stderr) = runPHP(array('-d', 'max_execution_time=20', 'sample/zipdump.php', '-f', "tests/data/$file"), '');
    list($z, $out) = parsed($file);
    check("zipdump $file: exit status", 0, $status);
    check("zipdump $file: no warnings", '', $stderr);
    check("zipdump $file: output", $out.dumped($z), $stdout);
}
list($status, $stdout, $stderr) = runPHP(array('sample/zipdump.php', '-h', '-f', 'tests/data/basic.zip'), '');
check('zipdump -h: exit status', 0, $status);
ob_start();
parsed('basic.zip')[0]->dump(array('hexdump' => true));
check('zipdump -h: output', ob_get_clean(), $stdout);
foreach (array('truncated.zip' => 'getData: 150 < 149 + 9', 'no_eocd.zip' => 'getData: 227 < 227 + 4') as $file => $msg) {
    list($status, $stdout, $stderr) = runPHP(array('sample/zipdump.php', '-f', "tests/data/$file"), '');
    check("zipdump $file: exit status", 1, $status);
    check("zipdump $file: message", "$msg\n", $stderr);
}

/*
 * dump -h: the bytes of each record (local file header with its data and data descriptor)
 */
function hexdumpOf($data, $offset, $length) {
    $b = new IO_Bit();
    $b->input($data);
    ob_start();
    $b->hexdump($offset, $length);
    return ob_get_clean();
}
function hexdumped($z) {
    ob_start();
    $z->dump(array('hexdump' => true));
    return ob_get_clean();
}
// record ranges: file => array(array(offset, length), ...)
$ranges = array(
    'descriptor.zip' => array(array(0, 35 + 5 + 16), array(56, 35 + 3 + 12), array(106, 51), array(157, 51), array(208, 22)),
    'records.zip' => array(array(0, 32), array(32, 12), array(44, 47), array(91, 9), array(100, 22)),
    'unknown.zip' => array(array(0, 32), array(32, 4)),
);
foreach ($ranges as $file => $range) {
    list($z, $out) = parsed($file);
    $d = data($file);
    $plain = explode("\n", rtrim(dumped($z), "\n"));
    $expect = '';
    $n = 0;
    foreach ($plain as $line) {
        if ((substr($line, 0, 1) !== ' ') && ($n > 0)) { // a record ends before the next unindented line
            $expect .= hexdumpOf($d, $range[$n - 1][0], $range[$n - 1][1]);
            $n = (strpos($line, 'Offset') === 0) ? -1 : $n;
        }
        if ((substr($line, 0, 1) !== ' ') && ($n >= 0)) {
            $n++;
        }
        $expect .= $line."\n";
    }
    check("dump -h $file: output", $expect, hexdumped($z));
    check("dump -h $file: record ranges", $range, array_map(function($i) { return array($i['Offset'], $i['Length']); }, $z->chunkInfoList));
}
// stub: offsets in the input
list($z, $out) = parsed('stub.zip', 8);
check('dump -h stub: first record', true, strpos(hexdumped($z), "Local file header #1\n  Signature: PK\x03\x04") === 0);
check('dump -h stub: first bytes at offset 8', true, strpos(hexdumped($z), "0x00000000                           50 4b 03 04") !== false);
check('dump without -h: no hexdump', false, strpos(dumped($z), '0123456789abcdef'));
foreach (array('basic.zip', 'empty.zip', 'dir.zip', 'descriptor.zip', 'records.zip', 'zip64.zip', 'unknown.zip') as $file) {
    list($status, $stdout, $stderr) = runPHP(array('sample/zipdump.php', '-h', '-f', "tests/data/$file"), '');
    list($z, $out) = parsed($file);
    check("zipdump -h $file: no warnings", '', $stderr);
    check("zipdump -h $file: output", $out.hexdumped($z), $stdout);
}

/*
 * build
 */
function built($z) {
    $e = null;
    try {
        return $z->build();
    } catch (IO_Bit_Exception $e) {
        return 'Exception: '.$e->getMessage();
    }
}
foreach (array('basic.zip' => 0, 'empty.zip' => 0, 'dir.zip' => 0, 'descriptor.zip' => 0, 'records.zip' => 0, 'zip64local.zip' => 0, 'zip64desc.zip' => 0, 'stub.zip' => 8) as $file => $offset) {
    list($z, $out) = parsed($file, $offset);
    check("build: $file round trip", data($file), built($z));
}
function parsed2($data, $offset = 0) {
    $z = new IO_Zip();
    ob_start();
    $z->parse($data, $offset);
    return array($z, ob_get_clean());
}
// stub with offsets from the start of the file (zip -A): the base is kept
$fixed = data('stub.zip');
list($z, $out) = parsed('stub.zip', 8);
foreach ($z->chunkList as $i => $c) {
    if ($c['Signature'] === "PK\x01\x02") {
        $p = $z->chunkInfoList[$i]['Offset'] + 42;
        $fixed = substr_replace($fixed, pack('V', $c['RelativeOffsetOfLocalHeader'] + 8), $p, 4);
    }
}
$fixed = substr_replace($fixed, pack('V', 111), strlen($fixed) - 11 - 6, 4);
list($z, $out) = parsed2($fixed, 8);
check('build: stub with file offsets round trip', $fixed, built($z));
$z->chunkList[0]['FileName'] = 'hello2.txt';
$z->chunkList[2]['FileName'] = 'hello2.txt';
list($z2, $out) = parsed2(built($z), 8);
check('build: stub with file offsets, edited: 2nd local offset', 8 + 45 + 1, $z2->chunkList[3]['RelativeOffsetOfLocalHeader']);
check('build: stub with file offsets, edited: cd offset', 8 + 103 + 1, end($z2->chunkList)['StartOffsetCentralDirectory']);
// edit: longer names, extra and comments; lengths and offsets recomputed, data kept
list($z, $out) = parsed('basic.zip');
$z->chunkList[0]['FileName'] = 'hello-hello.txt';     // +6
$z->chunkList[2]['FileName'] = 'hello-hello.txt';     // +6
$z->chunkList[2]['FileComment'] = 'first comment';    // +8
unset($z->chunkList[3]['Extra']);                     // -9
$z->chunkList[4]['ZIPComment'] = 'zip';               // -8
list($z2, $out) = parsed2(built($z));
check('build edit: local FileNameLen', 15, $z2->chunkList[0]['FileNameLen']);
check('build edit: data kept', 'hello', substr(built($z), $z2->offsetOfPayload, 5));
check('build edit: 2nd local offset', 45 + 6, $z2->chunkList[3]['RelativeOffsetOfLocalHeader']);
check('build edit: 2nd local found', 'world.txt', $z2->chunkList[1]['FileName']);
check('build edit: cd FileCommentLen', 13, $z2->chunkList[2]['FileCommentLen']);
check('build edit: cd ExtraLen', 0, $z2->chunkList[3]['ExtraLen']);
check('build edit: cd offset', 103 + 6, $z2->chunkList[4]['StartOffsetCentralDirectory']);
check('build edit: cd size', 124 + 6 + 8 - 9, $z2->chunkList[4]['SizeOfCentralDirectory']);
check('build edit: ZIPCommentLen', 3, $z2->chunkList[4]['ZIPCommentLen']);
check('build edit: counts and CRC kept', array(2, 2, $z->chunkList[2]['CRC32']),
      array($z2->chunkList[4]['TotalNumOfEntries'], $z2->chunkList[4]['TotalNumOfEntriesOnDisk'], $z2->chunkList[2]['CRC32']));
check('build edit: size', strlen(data('basic.zip')) + 6 + 6 + 8 - 9 - 8, strlen(built($z)));
// records that build cannot write
list($z, $out) = parsed('zip64.zip');
check('build: zip64 throws', 'Exception: build: unsupported record: 504b0606', built($z));
list($z, $out) = parsed('unknown.zip');
check('build: unknown throws', 'Exception: build: unsupported record: 504b0909', built($z));
list($z, $out) = parsed('basic.zip');
$z->chunkList[2]['RelativeOffsetOfLocalHeader'] = 1;
check('build: bad local offset throws', 'Exception: build: RelativeOffsetOfLocalHeader does not point to a local file header: 1', built($z));
check('build: nothing parsed throws', 'Exception: build: nothing parsed', built(new IO_Zip()));

/*
 * ziprebuild.php
 */
foreach (array('basic.zip', 'empty.zip', 'dir.zip', 'descriptor.zip', 'records.zip') as $file) {
    list($status, $stdout, $stderr) = runPHP(array('sample/ziprebuild.php', '-f', "tests/data/$file"), '');
    check("ziprebuild $file: exit status", 0, $status);
    check("ziprebuild $file: no warnings", '', $stderr);
    check("ziprebuild $file: output", data($file), $stdout);
}
list($status, $stdout, $stderr) = runPHP(array('sample/ziprebuild.php', '-o', '8', '-f', '-'), data('stub.zip'));
check('ziprebuild stdin -o 8: output', data('stub.zip'), $stdout);
foreach (array('truncated.zip' => 'getData: 150 < 149 + 9', 'zip64.zip' => 'build: unsupported record: 504b0606') as $file => $msg) {
    list($status, $stdout, $stderr) = runPHP(array('sample/ziprebuild.php', '-f', "tests/data/$file"), '');
    check("ziprebuild $file: exit status", 1, $status);
    check("ziprebuild $file: message", "$msg\n", $stderr);
    check("ziprebuild $file: no output", '', $stdout);
}
list($status, $stdout, $stderr) = runPHP(array('sample/ziprebuild.php'), '');
check('ziprebuild no argument: exit status', 1, $status);
check('ziprebuild no argument: usage', 0, strpos($stderr, 'Usage: php ziprebuild.php -f <zip_file>'));

echo "passed: $passed, failed: $failed".PHP_EOL;
exit($failed ? 1 : 0);
