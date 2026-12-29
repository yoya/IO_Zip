<?php
/*
 * generate synthetic ZIP test data for tests/run.php
 * usage: php tests/data/make.php
 *
 * Records are packed with pack() from APPNOTE.TXT (no zip library).
 * The deflated payload is a raw deflate stored block, so no zlib is needed.
 */

$dir = dirname(__FILE__);

function dostime($h, $m, $s) { return ($h << 11) | ($m << 5) | ($s >> 1); }
function dosdate($y, $m, $d) { return (($y - 1980) << 9) | ($m << 5) | $d; }

// $f: name, data (stored bytes), method, usize, time, date, need, flag,
//     lextra, cextra, comment, made, iattr, eattr, crc, hsize (sizes in local header)
function file_($f) {
    $f += array('method' => 0, 'usize' => strlen($f['data']), 'time' => dostime(12, 34, 56),
                'date' => dosdate(2026, 11, 27), 'need' => 10, 'flag' => 0,
                'lextra' => '', 'cextra' => '', 'comment' => '', 'made' => 0x031e,
                'iattr' => 0, 'eattr' => 0, 'crc' => crc32($f['data']), 'hsize' => true,
                'desc' => null, 'zip64' => false);
    return $f;
}
function local($f) {
    $c = $f['hsize'] ? strlen($f['data']) : 0;
    $u = $f['hsize'] ? $f['usize'] : 0;
    $crc = $f['hsize'] ? $f['crc'] : 0;
    if ($f['zip64']) { // 0xFFFFFFFF sizes, the real ones in the extra field 0x0001
        $f['lextra'] = pack('vvVVVV', 1, 16, $u, 0, $c, 0).$f['lextra'];
        $c = $u = 0xffffffff;
    }
    $s = "PK\x03\x04".pack('vvvvvVVVvv', $f['need'], $f['flag'], $f['method'], $f['time'], $f['date'],
                            $crc, $c, $u, strlen($f['name']), strlen($f['lextra']))
       .$f['name'].$f['lextra'].$f['data'];
    if (! is_null($f['desc'])) { // data descriptor, with or without signature
        $s .= $f['desc'].($f['zip64']
            ? pack('VVVVV', $f['crc'], strlen($f['data']), 0, $f['usize'], 0)
            : pack('VVV', $f['crc'], strlen($f['data']), $f['usize']));
    }
    return $s;
}
function central($f, $offset) {
    return "PK\x01\x02".pack('vvvvvvVVVvvvvvVV', $f['made'], $f['need'], $f['flag'], $f['method'],
                              $f['time'], $f['date'], $f['crc'], strlen($f['data']), $f['usize'],
                              strlen($f['name']), strlen($f['cextra']), strlen($f['comment']),
                              0, $f['iattr'], $f['eattr'], $offset)
          .$f['name'].$f['cextra'].$f['comment'];
}
function eocd($entries, $cdsize, $cdoffset, $comment = '') {
    return "PK\x05\x06".pack('vvvvVVv', 0, 0, $entries, $entries, $cdsize, $cdoffset, strlen($comment)).$comment;
}
// $mid: records between the local headers and the central directory
// $cdtail: records at the end of the central directory (digital signature)
// $beforeEnd: records after the central directory (Zip64)
function zip($files, $comment = '', $mid = '', $cdtail = '', $beforeEnd = '') {
    $locals = '';
    $offsets = array();
    foreach ($files as $i => $f) {
        $files[$i] = file_($f);
        $offsets[$i] = strlen($locals);
        $locals .= local($files[$i]);
    }
    $cd = '';
    foreach ($files as $i => $f) {
        $cd .= central($f, $offsets[$i]);
    }
    $cd .= $cdtail;
    $cdoffset = strlen($locals) + strlen($mid);
    return $locals.$mid.$cd.$beforeEnd.eocd(count($files), strlen($cd), $cdoffset, $comment);
}

$ut = "UT\x05\x00\x01".pack('V', 0x12345678);  // extended timestamp extra field
$basic = zip(array(
    array('name' => 'hello.txt', 'data' => "hello\n", 'comment' => 'first',
          'iattr' => 1, 'eattr' => 0x81a40000),
    // deflate: one stored block "world"
    array('name' => 'world.txt', 'data' => "\x01\x05\x00\xfa\xffworld", 'method' => 8,
          'usize' => 5, 'crc' => crc32('world'), 'need' => 20,
          'time' => dostime(0, 0, 0), 'date' => dosdate(1980, 1, 1),
          'lextra' => $ut, 'cextra' => $ut),
), 'zip comment');

$files = array(
    'basic.zip' => $basic,
    'empty.zip' => eocd(0, 0, 0),
    // directory entry (no data) with the largest DOS date and time
    'dir.zip' => zip(array(
        array('name' => 'dir/', 'data' => '', 'time' => dostime(23, 59, 58),
              'date' => dosdate(2107, 12, 31), 'eattr' => 0x41ed0010),
        array('name' => 'dir/f.txt', 'data' => 'x'),
    )),
    // general purpose flag bit 3: sizes only in the data descriptor (with signature),
    // and sizes in the header with a descriptor without signature
    'descriptor.zip' => zip(array(
        array('name' => 'a.txt', 'data' => 'hello', 'flag' => 8, 'hsize' => false,
              'desc' => "PK\x07\x08"),
        array('name' => 'b.txt', 'data' => 'abc', 'flag' => 8, 'desc' => ''),
    )),
    // archive extra data record and digital signature
    'records.zip' => zip(array(array('name' => 'a', 'data' => '1')), '',
                         "PK\x06\x08".pack('V', 4).'EXTR', "PK\x05\x05".pack('v', 3).'sig'),
    // Zip64 local file headers: sizes in the extra field, or in an 8 byte data
    // descriptor (with and without the sizes in the extra field)
    'zip64local.zip' => zip(array(
        array('name' => 'a.txt', 'data' => 'hello', 'need' => 45, 'zip64' => true),
    )),
    'zip64desc.zip' => zip(array(
        array('name' => 'a.txt', 'data' => 'hello', 'need' => 45, 'zip64' => true,
              'flag' => 8, 'hsize' => false, 'desc' => "PK\x07\x08"),
        array('name' => 'b.txt', 'data' => 'abc', 'need' => 45, 'zip64' => true,
              'flag' => 8, 'desc' => ''),
    )),
    // Zip64 end of central directory record and locator
    'zip64.zip' => zip(array(array('name' => 'a', 'data' => '1')), '', '', '',
                       "PK\x06\x06".pack('VVvvVVVVVVVVVV', 44, 0, 45, 45, 0, 0, 1, 0, 1, 0, 47, 0, 32, 0)
                       ."PK\x06\x07".pack('VVVV', 0, 79, 0, 1)),
    'unknown.zip' => local(file_(array('name' => 'a', 'data' => '1')))."PK\x09\x09junk",
    // self-extracting style stub before the archive (parse with offset 8)
    'stub.zip' => "MZstub\0\0".$basic,
    'truncated.zip' => substr($basic, 0, 150),   // inside the 1st central directory name
    'no_eocd.zip' => substr($basic, 0, 227),     // end of central directory removed
);

foreach ($files as $name => $data) {
    file_put_contents("$dir/$name", $data);
}
