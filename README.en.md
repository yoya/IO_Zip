IO_Zip
======

Japanese version: [README.md](README.md)

A PHP library for reading the structure of ZIP files. It requires IO_Bit.
It reads local file headers, the central directory, the end of central directory record and so on, in order from the start, into arrays (parse), dumps them (dump), and writes them back (build).
It does not extract file contents.
Not limited in use, free to copy and modify under the MIT license.
Please contact me if it does not work in your environment or if you want new features.

# License

MIT License

# Install

```
% composer require yoya/io_zip
```

Run the sample at the top of the project where you installed it with Composer (IO_Bit is loaded from `vendor/autoload.php` in the current directory).

# Usage

- zipdump.php (dumps the structure. `-f -` reads from standard input. `-h` adds the bytes of each record as a hex dump)

```
% php vendor/yoya/io_zip/sample/zipdump.php -f test.zip
Local file header #1
  Signature: PK^C^D
  VersionNeeded: 20
  GeneralFlag: 0
  CompressionMethod: 8
  LastModTime: 12,34,56
  LastModDate: 2026,11,27
  CRC32: 3875097840
  CompressSize: 18
  UncompressSize: 39
  FileNameLen: 9
  ExtraLen: 0
  FileName: hello.txt
Local file header #2
(omit)
Central directory structure #1
  Signature: PK^A^B
  VersionMadeBy: 798
  VersionNeeded: 20
(omit)
  RelativeOffsetOfLocalHeader: 0
  FileName: hello.txt
Central directory structure #2
(omit)
End of central directory record #1
  Signature: PK^E^F
  NumOfDisk: 0
  NumOfDiskWithStartCentralDirectory: 0
  TotalNumOfEntriesOnDisk: 2
  TotalNumOfEntries: 2
  SizeOfCentralDirectory: 111
  StartOffsetCentralDirectory: 104
  ZIPCommentLen: 0
OffsetPayload:39
OffsetCentralDirectory:104
```

`Signature` is printed as the raw bytes (the above is how it looks in less and the like).

- ziprebuild.php (builds the parsed archive again and writes it out. `-o <offset>` gives the offset where parse starts)

```
% php vendor/yoya/io_zip/sample/ziprebuild.php -f input.zip > output.zip
```

- Using it from PHP (lists the files from the central directory)

```php
<?php
require 'vendor/autoload.php';

$zip = new IO_Zip();
$zip->parse(file_get_contents('test.zip'));
foreach ($zip->chunkList as $chunk) {
    if ($chunk['Signature'] === "PK\x01\x02") { // Central directory structure
        $d = $chunk['LastModDate'];
        $t = $chunk['LastModTime'];
        printf("%-12s %6d %6d  %04d-%02d-%02d %02d:%02d:%02d\n", $chunk['FileName'],
               $chunk['UncompressSize'], $chunk['CompressSize'],
               $d['Year'], $d['Month'], $d['Day'], $t['Hour'], $t['Minute'], $t['Second']);
    }
}
```

```
% php list.php
hello.txt        39     18  2026-11-27 12:34:56
readme.txt        7      7  2026-11-27 12:34:56
```

# Design

| Class | Role |
|---|---|
| `IO_Zip` | The whole ZIP file. `parse()`, `dump()` and `build()` |
| `IO_Bit` (separate package) | Byte and bit level reading |

- `parse($zipdata, $offset = 0)` repeatedly reads a 4-byte signature and its record from `$offset`, and stops at the end of central directory record (`PK\x05\x06`) or at an unknown signature.
- The result is stored in properties.
  - `chunkList`: the array of records. Each has `Signature` (the 4 bytes as they are), and the rest are the fields of that kind of record
  - `offsetOfPayload`: the offset of the first (non-empty) file data
  - `offsetOfCentralDirectory`: the offset of the first central directory record
  - `chunkInfoList`: with the same keys as `chunkList`, the `Offset` and `Length` of each record in the input (a local file header includes its file data and data descriptor). Local file headers also have the file data `Data` and whether the data descriptor has its signature, `DescriptorSignature`
  - `zipdata`, `parseOffset`: the parsed input and the offset parse started at
- Records read
  - Local file header (`PK\x03\x04`): `VersionNeeded` to `ExtraLen`, plus `FileName` and `Extra` (absent when the length is 0). The file data is not put in `chunkList` but in `Data` of `chunkInfoList`
  - Central directory (`PK\x01\x02`): `VersionMadeBy` to `RelativeOffsetOfLocalHeader`, plus `FileName`, `Extra` and `FileComment`
  - End of central directory record (`PK\x05\x06`): `NumOfDisk` to `ZIPCommentLen`, plus `ZIPComment`
  - Digital signature (`PK\x05\x05`): `SizeOfData`, `SignatureData`
  - Archive extra data record (`PK\x06\x08`): `ExtraFieldLength`, `ExtraFieldData`
- `LastModTime` and `LastModDate` are the MS-DOS format split into arrays (`Hour`, `Minute`, `Second` and `Year`, `Month`, `Day`).
- For a local file header with bit 3 of the general purpose flag set, the data descriptor after the file data is read into `DataDescriptor` (`CRC32`, `CompressSize`, `UncompressSize`). When the header has no size, the data length is found by searching for a data descriptor signature (`PK\x07\x08`) whose compressed size equals the distance from the start of the data.
- At an unknown signature, it prints `Unknown: <hex> :<signature>` to standard output, adds a record with only `Signature`, and stops.
- `dump()` prints the name of the kind and a running number for each record, then `key: value` lines, and finally the two offsets. Array values are joined with `,`. The `hexdump` option (`-h` of zipdump.php) adds the bytes of each record after it.
- `build()` makes the ZIP bytes from `chunkList` and returns them.
  - Recomputed: `FileNameLen`, `ExtraLen`, `FileCommentLen`, `ZIPCommentLen`, `ExtraFieldLength`, `SizeOfData`, `RelativeOffsetOfLocalHeader`, `SizeOfCentralDirectory` and `StartOffsetCentralDirectory`. The offsets use the same base as the input (the start of the archive, or the start of the file including a stub such as a self-extractor's).
  - Written as parsed: the file data (`Data` of `chunkInfoList`), CRC32, sizes, entry counts and data descriptors. The bytes before the parse offset and after the end of central directory record are kept.
  - An unmodified parse builds the same bytes as the input.
  - It throws an IO_Bit_Exception when the records do not end with an end of central directory record, for the Zip64 end of central directory record and locator and unknown records, and when `RelativeOffsetOfLocalHeader` does not point to a local file header.
- Truncated data, or data without an end of central directory record, gives an IO_Bit_Exception. zipdump.php prints the message to STDERR and exits with status 1.

# Known limitations

- No extraction and no CRC check. build does not recompute the sizes or CRC32 when the file data is changed. The central directory size is computed from the first central directory (or digital signature) record to the end record.
- It only reads from the start in order; it does not look up the files from the end of central directory record or the central directory.
- Zip64 is supported for reading only. A file with a Zip64 end of central directory record and locator cannot be built. Values such as `CompressSize` stay 0xFFFFFFFF as in the header; the real values are in `Extra`.
- For a file without a size in the header, a data descriptor without its signature is not found, and the file data is taken as an unknown signature, which stops the parse.
- Encryption and the contents of extra fields (`Extra`) are not interpreted.
- The message for an unknown signature is printed to standard output by `parse()`.

# Test

```
% php -d include_path=.:../IO_Bit tests/run.php
```

IO_Bit is loaded from `vendor/` (after composer install) or include_path.

# Reference

- http://www.pkware.com/documents/casestudies/APPNOTE.TXT (the ZIP specification)
- http://www.vsft.com/hal/dostime.htm (MS-DOS date and time)

## Where IO_Bit is used

The integer fields of local file headers and the central directory are read with `getUI16LE()` and `getUI32LE()`.
When running without Composer, add the directories of each library to PHP's `include_path`.

[IO_Bit Wiki](https://github.com/yoya/IO_Bit/wiki)
