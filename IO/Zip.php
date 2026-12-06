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
                $hasDescriptor = ($chunk['GeneralFlag'] & 0x08) && ($dataSize > 0);
                if (($chunk['GeneralFlag'] & 0x08) && ($dataSize === 0)) {
                    // the size is only in the data descriptor after the data.
                    // find its signature followed by the size of the data before it.
                    $pos = $dataOffset;
                    while (($pos = strpos($zipdata, "PK\x07\x08", $pos)) !== false) {
                        if ((strlen($zipdata) >= $pos + 16) &&
                            (unpack('V', substr($zipdata, $pos + 8, 4))[1] === $pos - $dataOffset)) {
                            $dataSize = $pos - $dataOffset;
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
                        'CompressSize' => $reader->getUI32LE(),
                        'UncompressSize' => $reader->getUI32LE());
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
            case "PK\x06\x07": // H. Zip64 end of central directory locator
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
}
