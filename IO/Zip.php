<?php

if (is_readable('vendor/autoload.php')) {
    require 'vendor/autoload.php';
} else {
    require_once('IO/Bit.php');
}

// http://www.pkware.com/documents/casestudies/APPNOTE.TXT
// MS-Dos Date Time http://www.vsft.com/hal/dostime.htm

class IO_Zip {
    var $chunkList = null;
    var $offsetOfPayload = null;
    var $offsetOfCentralDirectory = null;
    // added for dump -h and build() (chunkList is unchanged)
    var $zipdata = null;       // the input of the last parse()
    var $parseOffset = null;   // the offset given to parse()
    var $chunkInfoList = null; // same keys as chunkList: Offset and Length of the record in the input,
                               // and for local file headers Data and DescriptorSignature
    static function signatureName($sig) {
        static $signatureTable = [
            "PK\x01\x02" => "Central directory structure",
            "PK\x03\x04" => "Local file header",
            "PK\x05\x05" => "Digital signature",
            "PK\x05\x06" => "End of central directory record",
            "PK\x06\x06" => "Zip64 end of central directory record",
            "PK\x06\x07" => "Zip64 end of central directory locator",
            "PK\x06\x08" => "Archive extra data record",
        ];
        if (isset($signatureTable[$sig])) {
            return $signatureTable[$sig];
        }
        return "Unknown Signature";
    }
    // data of the Zip64 extended information extra field (0x0001), or null
    static function zip64ExtraField($extra) {
        $length = strlen($extra);
        for ($pos = 0; $pos + 4 <= $length; $pos += 4 + $field['size']) {
            $field = unpack('vid/vsize', substr($extra, $pos, 4));
            if ($field['id'] === 0x0001) {
                return (string) substr($extra, $pos + 4, $field['size']);
            }
        }
        return null;
    }
    function getUI64LE($reader) {
        $low = $reader->getUI32LE();
        return $reader->getUI32LE() * 4294967296 + $low;
    }
    function parse($zipdata, $offset = 0) {
        $reader = new IO_Bit();
        $reader->input($zipdata);
        $reader->setOffset($offset, 0);
        /*
         * zip header info
         */
        $this->chunkList = array();
        $this->offsetOfPayload = null;
        $this->offsetOfCentralDirectory = null;
        $this->zipdata = $zipdata;
        $this->parseOffset = $offset;
        $this->chunkInfoList = array();
        $done = false;
        while (true) {
            $chunkOffset = $reader->getOffset()[0];
            $info = array();
            $signature = $reader->getData(4);
            $chunk = ['Signature' => $signature];
            switch ($signature) {
              case "PK\x03\x04": // A. Local file header
                $chunk['VersionNeeded'] = $reader->getUI16LE();
                $chunk['GeneralFlag'] = $reader->getUI16LE();
                $chunk['CompressionMethod'] = $reader->getUI16LE();
                $chunk['LastModTime'] = $this->getDosTime($reader);
                $chunk['LastModDate'] = $this->getDosDate($reader);
                $chunk['CRC32'] = $reader->getUI32LE();
                $chunk['CompressSize'] = $reader->getUI32LE();
                $chunk['UncompressSize'] = $reader->getUI32LE();
                $chunk['FileNameLen'] = $reader->getUI16LE();
                $chunk['ExtraLen'] = $reader->getUI16LE();
                if ($chunk['FileNameLen']) {
                    $chunk['FileName'] = $reader->getData($chunk['FileNameLen']);
                }
                if ($chunk['ExtraLen']) {
                    $chunk['Extra'] = $reader->getData($chunk['ExtraLen']);
                }
                $dataOffset = $reader->getOffset()[0];
                $dataSize = $chunk['CompressSize'];
                // Zip64: with the extra field, the data descriptor has 8 byte
                // sizes, and a size of 0xFFFFFFFF in the header is in the field
                // (uncompressed size, compressed size)
                $zip64 = self::zip64ExtraField(self::field($chunk, 'Extra'));
                if (($dataSize === 0xffffffff) && (strlen((string) $zip64) >= 16)) {
                    $sizes = new IO_Bit();
                    $sizes->input(substr($zip64, 8, 8));
                    $dataSize = $this->getUI64LE($sizes);
                    if ($dataSize > strlen($zipdata) - $dataOffset) {
                        throw new IO_Bit_Exception("parse: Zip64 compressed size $dataSize is beyond the end of data");
                    }
                }
                $hasDescriptor = ($chunk['GeneralFlag'] & 0x08) && ($dataSize > 0);
                if (($chunk['GeneralFlag'] & 0x08) && ($dataSize === 0)) {
                    // the size is only in the data descriptor after the data.
                    // find its signature followed by the size of the data before it.
                    $pos = $dataOffset;
                    $sizeBytes = is_null($zip64) ? 4 : 8;
                    while (($pos = strpos($zipdata, "PK\x07\x08", $pos)) !== false) {
                        $size = $pos - $dataOffset;
                        if ((strlen($zipdata) >= $pos + 8 + 2 * $sizeBytes) &&
                            (substr($zipdata, $pos + 8, $sizeBytes) === substr(pack('VV', $size & 0xffffffff, $size >> 32), 0, $sizeBytes))) {
                            $dataSize = $size;
                            $hasDescriptor = true;
                            break;
                        }
                        $pos++;
                    }
                }
                $info['Data'] = (string) substr($zipdata, $dataOffset, $dataSize);
                $info['DescriptorSignature'] = false;
                if ($dataSize) {
                    // B. File data
                    // $this->chunkList []= $reader->getData($dataSize);
                    if (is_null($this->offsetOfPayload)) {
                        $this->offsetOfPayload = $dataOffset;
                    }
                    $reader->incrementOffset($dataSize, 0);
                }
                if ($hasDescriptor) {
                    // C. Data descriptor (the signature is optional)
                    if (substr($zipdata, $reader->getOffset()[0], 4) === "PK\x07\x08") {
                        $info['DescriptorSignature'] = true;
                        $reader->incrementOffset(4, 0);
                    }
                    $chunk['DataDescriptor'] = array(
                        'CRC32' => $reader->getUI32LE(),
                        'CompressSize' => is_null($zip64) ? $reader->getUI32LE() : $this->getUI64LE($reader),
                        'UncompressSize' => is_null($zip64) ? $reader->getUI32LE() : $this->getUI64LE($reader));
                }
                break;
            case "PK\x06\x08": // E. Archive extra data record
                $chunk['ExtraFieldLength'] = $reader->getUI32LE();
                if ($chunk['ExtraFieldLength']) {
                    $chunk['ExtraFieldData'] = $reader->getData($chunk['ExtraFieldLength']);
                }
                break;
            case "PK\x01\x02": // F. Central directory structure
                if (is_null($this->offsetOfCentralDirectory)) {
                    $this->offsetOfCentralDirectory = $reader->getOffset()[0] - 4;
                }
                $chunk['VersionMadeBy'] = $reader->getUI16LE();
                $chunk['VersionNeeded'] = $reader->getUI16LE();
                $chunk['GeneralFlag'] = $reader->getUI16LE();
                $chunk['CompressionMethod'] = $reader->getUI16LE();
                $chunk['LastModTime'] = $this->getDosTime($reader);
                $chunk['LastModDate'] = $this->getDosDate($reader);
                $chunk['CRC32'] = $reader->getUI32LE();
                $chunk['CompressSize'] = $reader->getUI32LE();
                $chunk['UncompressSize'] = $reader->getUI32LE();
                $chunk['FileNameLen'] = $reader->getUI16LE();
                $chunk['ExtraLen'] = $reader->getUI16LE();
                $chunk['FileCommentLen'] = $reader->getUI16LE();
                $chunk['DiskNumberStart'] = $reader->getUI16LE();
                $chunk['InternalFileAttr'] = $reader->getUI16LE();
                $chunk['ExternalFileAttr'] = $reader->getUI32LE();
                $chunk['RelativeOffsetOfLocalHeader'] = $reader->getUI32LE();
                if ($chunk['FileNameLen']) {
                    $chunk['FileName'] = $reader->getData($chunk['FileNameLen']);
                }
                if ($chunk['ExtraLen']) {
                    $chunk['Extra'] = $reader->getData($chunk['ExtraLen']);
                }
                if ($chunk['FileCommentLen']) {
                    $chunk['FileComment'] = $reader->getData($chunk['FileCommentLen']);
                }
                if ($chunk['CompressSize']) {
                    // nothing to do
                }
                break;
            case "PK\x05\x05": // Digital signature
                $chunk['SizeOfData'] = $reader->getUI16LE();
                if ($chunk['SizeOfData']) {
                    $chunk['SignatureData'] = $reader->getData($chunk['SizeOfData']);
                }
                break;
            case "PK\x05\x06": // I. End of central directory record
                $chunk['NumOfDisk'] = $reader->getUI16LE();
                $chunk['NumOfDiskWithStartCentralDirectory'] = $reader->getUI16LE();
                $chunk['TotalNumOfEntriesOnDisk'] = $reader->getUI16LE();
                $chunk['TotalNumOfEntries'] = $reader->getUI16LE();
                $chunk['SizeOfCentralDirectory'] = $reader->getUI32LE();
                $chunk['StartOffsetCentralDirectory'] = $reader->getUI32LE();
                $chunk['ZIPCommentLen'] = $reader->getUI16LE();
                if ($chunk['ZIPCommentLen']) {
                    $chunk['ZIPComment'] = $reader->getData($chunk['ZIPCommentLen']);
                }
                $done = true;
                break ;
            case "PK\x06\x06": // G. Zip64 end of central directory record
                $size = $this->getUI64LE($reader); // of the rest of the record
                if ($size < 44) {
                    throw new IO_Bit_Exception("parse: too small Zip64 end of central directory record: $size");
                }
                $chunk['SizeOfRecord'] = $size;
                $chunk['VersionMadeBy'] = $reader->getUI16LE();
                $chunk['VersionNeeded'] = $reader->getUI16LE();
                $chunk['NumOfDisk'] = $reader->getUI32LE();
                $chunk['NumOfDiskWithStartCentralDirectory'] = $reader->getUI32LE();
                $chunk['TotalNumOfEntriesOnDisk'] = $this->getUI64LE($reader);
                $chunk['TotalNumOfEntries'] = $this->getUI64LE($reader);
                $chunk['SizeOfCentralDirectory'] = $this->getUI64LE($reader);
                $chunk['StartOffsetCentralDirectory'] = $this->getUI64LE($reader);
                if ($size > 44) {
                    $chunk['ExtensibleData'] = $reader->getData($size - 44);
                }
                break;
            case "PK\x06\x07": // H. Zip64 end of central directory locator
                $chunk['NumOfDiskWithStartZip64EndOfCentralDirectory'] = $reader->getUI32LE();
                $chunk['OffsetZip64EndOfCentralDirectory'] = $this->getUI64LE($reader);
                $chunk['TotalNumOfDisks'] = $reader->getUI32LE();
                break;
            default:
                echo "Unknown: ".bin2hex($signature)." :$signature\n";
                $done = true;
                break ;
            }
            $this->chunkList []= $chunk;
            $info['Offset'] = $chunkOffset;
            $info['Length'] = $reader->getOffset()[0] - $chunkOffset;
            $this->chunkInfoList []= $info;
            if ($done) {
                break;
            }
        }
    }
    function getDosTime(&$reader) {
        $dostime = $reader->getUI16LE();
        $hour = $dostime >> (16 - 5);
        $minute = ($dostime >> (16 - 5 - 6)) & 0x3f;
        $second = ($dostime & 0x1f) * 2;
        return array('Hour' => $hour, 'Minute' => $minute, 'Second' => $second);
    }
    function getDosDate(&$reader) {
        $dosdate = $reader->getUI16LE();
        $year  = ($dosdate >> (16 - 7)) + 1980;
        $month = ($dosdate >> (16 - 7 - 4)) & 0x0f;
        $day   =  $dosdate & 0x1f;
        return array('Year' => $year, 'Month' => $month, 'Day' => $day);
    }
    function dump($opt = array()) {
        $hexdump = (empty($opt['hexdump']) === false) && is_string($this->zipdata);
        if ($hexdump) {
            $bit = new IO_Bit();
            $bit->input($this->zipdata);
        }
        $sigCountTable = [];
        foreach ($this->chunkList as $idx => $chunk) {
            $sig = $chunk["Signature"];
            if (isset($sigCountTable[$sig])) {
                $sigCountTable[$sig] += 1;
            } else {
                $sigCountTable[$sig] = 1;
            }
            $sigCount = $sigCountTable[$sig];
            echo self::signatureName($sig)." #".$sigCount.PHP_EOL;
            foreach ($chunk as $key => $value) {
                if (is_array($value)) {
                    $value = implode(",", $value);
                }
                echo "  $key: $value".PHP_EOL;
            }
            if ($hexdump && isset($this->chunkInfoList[$idx])) {
                $info = $this->chunkInfoList[$idx];
                $bit->hexdump($info['Offset'], $info['Length']);
            }
        }
        echo "OffsetPayload:{$this->offsetOfPayload}".PHP_EOL;
        echo "OffsetCentralDirectory:{$this->offsetOfCentralDirectory}".PHP_EOL;
    }

    function putDosTime($writer, $t) {
        $writer->putUI16LE(($t['Hour'] << 11) | ($t['Minute'] << 5) | ($t['Second'] >> 1));
    }
    function putDosDate($writer, $d) {
        $writer->putUI16LE((($d['Year'] - 1980) << 9) | ($d['Month'] << 5) | $d['Day']);
    }
    static function field($chunk, $key) {
        return isset($chunk[$key]) ? $chunk[$key] : '';
    }
    /*
     * build: write the archive from chunkList.
     *   Recomputed: FileNameLen, ExtraLen, FileCommentLen, ZIPCommentLen,
     *   ExtraFieldLength, SizeOfData, RelativeOffsetOfLocalHeader,
     *   SizeOfCentralDirectory and StartOffsetCentralDirectory (with the same
     *   base as the input: the start of the file or of the archive).
     *   Kept as parsed: the file data (chunkInfoList[]['Data']), CRC32, sizes,
     *   entry counts and data descriptors. The bytes before the parse offset
     *   and after the end of central directory record are kept.
     */
    function build($opts = array()) {
        if (is_null($this->chunkList) || is_null($this->chunkInfoList)) {
            throw new IO_Bit_Exception("build: nothing parsed");
        }
        // offset base of the input (start of the file or of the archive)
        $origCdStart = null;
        $localKeyByOffset = array();
        foreach ($this->chunkList as $idx => $chunk) {
            $sig = $chunk['Signature'];
            if (! in_array($sig, array("PK\x03\x04", "PK\x06\x08", "PK\x01\x02", "PK\x05\x05", "PK\x05\x06"), true)) {
                throw new IO_Bit_Exception("build: unsupported record: ".bin2hex($sig));
            }
            $info = $this->chunkInfoList[$idx];
            if ($sig === "PK\x03\x04") {
                $localKeyByOffset[$info['Offset']] = $idx;
            }
            if (is_null($origCdStart) && (($sig === "PK\x01\x02") || ($sig === "PK\x05\x05") || ($sig === "PK\x05\x06"))) {
                $origCdStart = $info['Offset'];
            }
        }
        $eocd = end($this->chunkList);
        if (($eocd === false) || ($eocd['Signature'] !== "PK\x05\x06")) {
            throw new IO_Bit_Exception("build: no end of central directory record");
        }
        $base = $origCdStart - $eocd['StartOffsetCentralDirectory'];
        // the local file headers and the records before the central directory
        $writer = new IO_Bit();
        $writer->putData((string) substr($this->zipdata, 0, $this->parseOffset));
        $newOffset = array();
        $cdStart = null;
        foreach ($this->chunkList as $idx => $chunk) {
            $info = $this->chunkInfoList[$idx];
            $sig = $chunk['Signature'];
            $pos = $writer->getOffset()[0];
            $newOffset[$idx] = $pos;
            if (is_null($cdStart) && (($sig === "PK\x01\x02") || ($sig === "PK\x05\x05") || ($sig === "PK\x05\x06"))) {
                $cdStart = $pos;
            }
            $writer->putData($sig);
            switch ($sig) {
              case "PK\x03\x04":
                $name = self::field($chunk, 'FileName');
                $extra = self::field($chunk, 'Extra');
                $writer->putUI16LE($chunk['VersionNeeded']);
                $writer->putUI16LE($chunk['GeneralFlag']);
                $writer->putUI16LE($chunk['CompressionMethod']);
                $this->putDosTime($writer, $chunk['LastModTime']);
                $this->putDosDate($writer, $chunk['LastModDate']);
                $writer->putUI32LE($chunk['CRC32']);
                $writer->putUI32LE($chunk['CompressSize']);
                $writer->putUI32LE($chunk['UncompressSize']);
                $writer->putUI16LE(strlen($name));
                $writer->putUI16LE(strlen($extra));
                $writer->putData($name.$extra);
                $writer->putData($info['Data']);
                if (isset($chunk['DataDescriptor'])) {
                    if ($info['DescriptorSignature']) {
                        $writer->putData("PK\x07\x08");
                    }
                    $desc = $chunk['DataDescriptor'];
                    $writer->putUI32LE($desc['CRC32']);
                    $zip64 = self::zip64ExtraField($extra);
                    foreach (array($desc['CompressSize'], $desc['UncompressSize']) as $size) {
                        if (is_null($zip64)) {
                            $writer->putUI32LE($size);
                        } else {
                            $writer->putUI32LE($size & 0xffffffff);
                            $writer->putUI32LE($size >> 32);
                        }
                    }
                }
                break;
              case "PK\x06\x08":
                $data = self::field($chunk, 'ExtraFieldData');
                $writer->putUI32LE(strlen($data));
                $writer->putData($data);
                break;
              case "PK\x01\x02":
                $name = self::field($chunk, 'FileName');
                $extra = self::field($chunk, 'Extra');
                $comment = self::field($chunk, 'FileComment');
                $origLocal = $chunk['RelativeOffsetOfLocalHeader'] + $base;
                if (! isset($localKeyByOffset[$origLocal])) {
                    throw new IO_Bit_Exception("build: RelativeOffsetOfLocalHeader does not point to a local file header: ".$chunk['RelativeOffsetOfLocalHeader']);
                }
                $writer->putUI16LE($chunk['VersionMadeBy']);
                $writer->putUI16LE($chunk['VersionNeeded']);
                $writer->putUI16LE($chunk['GeneralFlag']);
                $writer->putUI16LE($chunk['CompressionMethod']);
                $this->putDosTime($writer, $chunk['LastModTime']);
                $this->putDosDate($writer, $chunk['LastModDate']);
                $writer->putUI32LE($chunk['CRC32']);
                $writer->putUI32LE($chunk['CompressSize']);
                $writer->putUI32LE($chunk['UncompressSize']);
                $writer->putUI16LE(strlen($name));
                $writer->putUI16LE(strlen($extra));
                $writer->putUI16LE(strlen($comment));
                $writer->putUI16LE($chunk['DiskNumberStart']);
                $writer->putUI16LE($chunk['InternalFileAttr']);
                $writer->putUI32LE($chunk['ExternalFileAttr']);
                $writer->putUI32LE($newOffset[$localKeyByOffset[$origLocal]] - $base);
                $writer->putData($name.$extra.$comment);
                break;
              case "PK\x05\x05":
                $data = self::field($chunk, 'SignatureData');
                $writer->putUI16LE(strlen($data));
                $writer->putData($data);
                break;
              case "PK\x05\x06":
                $comment = self::field($chunk, 'ZIPComment');
                $writer->putUI16LE($chunk['NumOfDisk']);
                $writer->putUI16LE($chunk['NumOfDiskWithStartCentralDirectory']);
                $writer->putUI16LE($chunk['TotalNumOfEntriesOnDisk']);
                $writer->putUI16LE($chunk['TotalNumOfEntries']);
                $writer->putUI32LE($pos - $cdStart);
                $writer->putUI32LE($cdStart - $base);
                $writer->putUI16LE(strlen($comment));
                $writer->putData($comment);
                break;
            }
        }
        $info = end($this->chunkInfoList);
        $writer->putData((string) substr($this->zipdata, $info['Offset'] + $info['Length']));
        return $writer->output();
    }
}
