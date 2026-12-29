IO_Zip
======

English version: [README.en.md](README.en.md)

ZIP ファイルの構造を読む為の PHP ライブラリです。IO_Bit が必要です。
ローカルファイルヘッダ、中央ディレクトリ、中央ディレクトリ終端レコードなどを先頭から順に配列に読み込み (parse)、ダンプし (dump)、書き出し (build) ます。
ファイルの中身の展開はしません。
利用に制限はかけません。コピーも改変もご自由にどうぞ。MIT ライセンスにしました。
自分の環境だと動かないとか、機能が欲しいとかいった要望があれば連絡下さい。

# License

MIT License

# Install

```
% composer require yoya/io_zip
```

サンプルは、Composer で入れたプロジェクトのトップで動かして下さい (IO_Bit をカレントディレクトリの `vendor/autoload.php` から読みます)。

# Usage

- zipdump.php (構造のダンプ。`-f -` で標準入力から読みます。`-h` で各レコードのバイト列を 16 進ダンプで添えます)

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

`Signature` はバイト列をそのまま出力します (上は less などで見たときの表示です)。

- ziprebuild.php (parse した結果から build し直して書き出す。`-o <offset>` で parse の開始位置を指定します)

```
% php vendor/yoya/io_zip/sample/ziprebuild.php -f input.zip > output.zip
```

- PHP から使う例 (中央ディレクトリからファイルの一覧を出す)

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

# 設計概要

| クラス | 役割 |
|---|---|
| `IO_Zip` | ZIP ファイル全体。`parse()`、`dump()`、`build()` |
| `IO_Bit` (別パッケージ) | バイト・ビット単位の読み込み |

- `parse($zipdata, $offset = 0)` は、`$offset` から 4 バイトのシグネチャを読んではレコードを読む、を繰り返し、中央ディレクトリ終端レコード (`PK\x05\x06`) か、知らないシグネチャで止まります。
- 結果はプロパティに入ります。
  - `chunkList`: レコードの配列。どれも `Signature` (4 バイトのまま) を持ち、残りはレコードの種類ごとのフィールドです
  - `offsetOfPayload`: 最初の (空でない) ファイルデータの位置
  - `offsetOfCentralDirectory`: 最初の中央ディレクトリのレコードの位置
  - `chunkInfoList`: `chunkList` と同じキーで、各レコードの入力の中の位置 `Offset` と長さ `Length` (ローカルファイルヘッダはファイルデータとデータデスクリプタを含む)。ローカルファイルヘッダには、ファイルデータ `Data` と、データデスクリプタのシグネチャの有無 `DescriptorSignature` も入ります
  - `zipdata`, `parseOffset`: parse した入力と開始位置
- 読むレコード
  - ローカルファイルヘッダ (`PK\x03\x04`): `VersionNeeded` から `ExtraLen` までと、`FileName`, `Extra` (長さが 0 なら無し)。ファイルデータは `chunkList` には入れず、`chunkInfoList` の `Data` に入れます
  - 中央ディレクトリ (`PK\x01\x02`): `VersionMadeBy` から `RelativeOffsetOfLocalHeader` までと、`FileName`, `Extra`, `FileComment`
  - 中央ディレクトリ終端レコード (`PK\x05\x06`): `NumOfDisk` から `ZIPCommentLen` までと `ZIPComment`
  - デジタル署名 (`PK\x05\x05`): `SizeOfData`, `SignatureData`
  - アーカイブ追加データレコード (`PK\x06\x08`): `ExtraFieldLength`, `ExtraFieldData`
- `LastModTime` と `LastModDate` は MS-DOS 形式を分けた配列 (`Hour`, `Minute`, `Second` と `Year`, `Month`, `Day`) です。
- 汎用フラグのビット 3 が立ったローカルファイルヘッダは、ファイルデータの後のデータデスクリプタを `DataDescriptor` (`CRC32`, `CompressSize`, `UncompressSize`) に読みます。ヘッダにサイズが無いときは、データデスクリプタのシグネチャ (`PK\x07\x08`) のうち、その中の圧縮サイズがデータの先頭からの距離と合うものを探して、データの長さにします。
- 知らないシグネチャでは、`Unknown: <16進> :<シグネチャ>` を標準出力に出し、`Signature` だけのレコードを足して止まります。
- `dump()` はレコードごとに種類の名前と通し番号、`キー: 値` を出力し、最後に 2 つの位置を出します。配列の値は `,` でつなぎます。`hexdump` オプション (zipdump.php の `-h`) で、各レコードの後にそのバイト列を添えます。
- `build()` は `chunkList` から ZIP のバイト列を作って返します。
  - 計算し直すもの: `FileNameLen`, `ExtraLen`, `FileCommentLen`, `ZIPCommentLen`, `ExtraFieldLength`, `SizeOfData`, `RelativeOffsetOfLocalHeader`, `SizeOfCentralDirectory`, `StartOffsetCentralDirectory`。位置の基準は入力に合わせます (アーカイブの先頭か、自己展開形式などでスタブを含むファイルの先頭か)。
  - parse したまま書くもの: ファイルデータ (`chunkInfoList` の `Data`)、CRC32、サイズ、エントリ数、データデスクリプタ。parse の開始位置より前と、中央ディレクトリ終端レコードより後のバイト列もそのまま残します。
  - 手を加えなければ、入力と同じバイト列になります。
  - 中央ディレクトリ終端レコードで終わっていないとき、Zip64 の終端レコード・ロケータや知らないレコードがあるとき、`RelativeOffsetOfLocalHeader` がローカルファイルヘッダを指していないときは IO_Bit_Exception を投げます。
- データが途中で切れているときや、中央ディレクトリ終端レコードが無いときは、IO_Bit_Exception が投げられます。zipdump.php はメッセージを STDERR に出し、終了コード 1 で終わります。

# 既知の制限

- 展開と CRC の確認はありません。build はファイルデータを変えてもサイズや CRC32 を計算し直しません。中央ディレクトリのサイズは、最初の中央ディレクトリ (かデジタル署名) のレコードから終端レコードまでとして計算します。
- 先頭から順に読むだけで、中央ディレクトリ終端レコードや中央ディレクトリから各ファイルの位置を引くことはしません。
- Zip64 は読み込みだけの対応です。Zip64 の終端レコードとロケータがあるファイルは build できません。`CompressSize` などの値はヘッダの 0xFFFFFFFF のままで、実際の値は `Extra` の中にあります。
- ヘッダにサイズが無いファイルの、シグネチャの無いデータデスクリプタは見つけられず、ファイルデータを知らないシグネチャとして止まります。
- 暗号化や拡張フィールド (`Extra`) の中身は解釈しません。
- 知らないシグネチャのメッセージは、`parse()` が標準出力に出します。

# Test

```
% php -d include_path=.:../IO_Bit tests/run.php
```

IO_Bit は `vendor/` (composer install した場合) か include_path から読みます。

# Reference

- http://www.pkware.com/documents/casestudies/APPNOTE.TXT (ZIP の仕様)
- http://www.vsft.com/hal/dostime.htm (MS-DOS の日付と時刻)

## IO_Bit の利用箇所

ローカルファイルヘッダや中央ディレクトリの整数フィールドを `getUI16LE()` と `getUI32LE()` で読み取ります。
Composer を使わずに実行する場合は、各ライブラリを置いたディレクトリを PHP の `include_path` に含めてください。

[IO_Bit Wiki](https://github.com/yoya/IO_Bit/wiki)
