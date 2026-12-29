--TEST--
Context: manage generators, generate chunks, batch, biomes, palette
--EXTENSIONS--
overworldgen
--FILE--
<?php
use OverworldGen\Context;
use OverworldGen\Exception;

$ctx = new Context();
$g = $ctx->openGenerator(42);
var_dump($g === $ctx->openGenerator(42));            // same spec -> same ID
$n = $ctx->openGenerator(42, 'nether');
var_dump($n !== $g, count($ctx->generators()));
var_dump($ctx->generators()[$g]['seed']);

$blob = $ctx->generate($g, 3, -4, Context::STAGE_FEATURES);
$d = Context::decodeChunk($blob);
var_dump($d['chunkX'], $d['chunkZ'], $d['stage'], $d['biomesExpanded'], count($d['sections']));
var_dump(Context::decodeChunk($ctx->generate($g, 0, 0, 1, Context::FLAG_NATIVE_BIOMES))['biomesExpanded']);

$r = $ctx->generateBatch($g, [[0, 0], [1000, 0], [2, 2]]);
var_dump(is_string($r[0]), $r[1], is_string($r[2]), $ctx->lastError());
var_dump($ctx->generateBatch($g, []));
$ctx->prefetch($g, [[0, 0]]);

var_dump($ctx->biomeAt($g, 0, 5, 0), $ctx->biomeAt($g, 0, 500, 0));
var_dump(is_array($ctx->stats($g)));
var_dump($ctx->lootTables($g, 0, 0));
var_dump(count($ctx->palette()), $ctx->palette()[1]['name'], $ctx->paletteHash());
var_dump($ctx->biomes()[0]['java'], is_array($ctx->mappingReport()), strlen($ctx->paletteJson()) > 10);

$ctx->closeGenerator($n);
try { $ctx->generate($n, 0, 0); } catch (ValueError $e) { echo "ValueError\n"; }
try { $ctx->generate($g, 0, 0, 9); } catch (ValueError $e) { echo "ValueError stage\n"; }
try { $ctx->generate($g, 0, 0, 3, 8); } catch (ValueError $e) { echo "ValueError flags\n"; }
try { $ctx->generate($g, 1 << 40, 0); } catch (ValueError $e) { echo "ValueError range\n"; }
try { $ctx->generateBatch($g, [[1, 'a']]); } catch (TypeError $e) { echo "TypeError\n"; }
try { $ctx->openGenerator(1, 'nether', 'amplified'); }
catch (Exception $e) { var_dump($e->getCode() === Exception::ERR_CONFIG); }
try { new Context(['worker_threads' => 0]); }
catch (Exception $e) { var_dump($e->getCode() === Exception::ERR_CONFIG, str_contains($e->getMessage(), 'worker_threads')); }
try { serialize($ctx); } catch (\Exception $e) { echo "no serialize\n"; }
try { clone $ctx; } catch (Error $e) { echo "no clone\n"; }
var_dump(Context::abiVersion(), is_string(Context::version()));
?>
--EXPECTF--
bool(true)
bool(true)
int(2)
int(42)
int(3)
int(-4)
int(3)
bool(true)
int(1)
bool(false)
bool(true)
int(4)
bool(true)
string(%d) "mock: chunk 1000 fails"
array(0) {
}
int(1)
NULL
bool(true)
array(0) {
}
int(2)
string(15) "minecraft:stone"
string(16) "1122334455667788"
string(16) "minecraft:plains"
bool(true)
bool(true)
ValueError
ValueError stage
ValueError flags
ValueError range
TypeError
bool(true)
bool(true)
bool(true)
no serialize
no clone
int(1)
bool(true)
