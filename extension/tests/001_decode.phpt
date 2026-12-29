--TEST--
Context::decodeChunk() parses a hand-built ChunkBlob v1 and rejects broken blobs
--EXTENSIONS--
overworldgen
--FILE--
<?php
use OverworldGen\Context;
use OverworldGen\Exception;

$hdr  = 'OGB1' . pack('vv', 1, 0) . pack('V', 0xFFFFFFFF) . pack('V', 5) . pack('V', 0xFFFFFFC0)
      . pack('v', 1) . chr(3) . chr(0) . pack('P', 0x1122334455667788);
$sec  = pack('v', 0xFFFC) . chr(1) . chr(0);
$words = pack('V', 1) . str_repeat("\0\0\0\0", 127);
$sec .= chr(1) . chr(0) . pack('v', 2) . pack('VV', 0, 7) . $words;   // blocks, 1 bit
$sec .= chr(0) . chr(0) . pack('v', 1) . pack('V', 3);                // biomes uniform
$blob = $hdr . $sec;

$d = Context::decodeChunk($blob, true);
var_dump($d['chunkX'], $d['chunkZ'], $d['minY'], $d['stage'], $d['paletteHash'], $d['hasWaterLayer']);
$s = $d['sections'][0];
var_dump($s['y'], $s['blocks']['bits'], $s['blocks']['palette'], strlen($s['blocks']['words']));
var_dump($s['blocks']['values'][0], $s['blocks']['values'][1], count($s['blocks']['values']));
var_dump($s['water'], $s['biomes']['palette'], count($s['biomes']['values']));

foreach ([substr($blob, 0, 10), $blob . "x", 'XXXX' . substr($blob, 4), substr($blob, 0, -1)] as $bad) {
    try { Context::decodeChunk($bad); echo "no error\n"; }
    catch (Exception $e) { echo $e->getCode() === Exception::ERR_BLOB ? "ERR_BLOB\n" : "other\n"; }
}
?>
--EXPECT--
int(-1)
int(5)
int(-64)
int(3)
string(16) "1122334455667788"
bool(false)
int(-4)
int(1)
array(2) {
  [0]=>
  int(0)
  [1]=>
  int(7)
}
int(512)
int(7)
int(0)
int(4096)
NULL
array(1) {
  [0]=>
  int(3)
}
int(64)
ERR_BLOB
ERR_BLOB
ERR_BLOB
ERR_BLOB
