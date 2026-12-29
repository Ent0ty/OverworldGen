<?php

declare(strict_types=1);

namespace entoty\overworldgen\Metrics;

use pmmp\thread\ThreadSafe;
use function count;
use function explode;
use function fclose;
use function fgets;
use function file_put_contents;
use function flock;
use function fopen;
use function fseek;
use function fstat;
use function ftell;
use function fwrite;
use function is_file;
use function is_resource;
use function stream_get_contents;
use function trim;
use const LOCK_EX;
use const LOCK_UN;

/**
 * File-backed counters shared between generator workers and the main thread.
 * Static properties are thread-local in PocketMine workers, so a shared
 * counter has to live outside the thread's memory.
 *
 * Readers track a byte offset instead of summing the whole file: snapshotFrom()
 * reads only the lines appended since the last offset. trimToOffset() must be
 * called with the offset of the snapshot that just got consumed, otherwise
 * lines appended in between would be lost or counted twice.
 */
final class ThreadSafeStats extends ThreadSafe{

	public const GENERATED = 0;
	public const FALLBACK = 1;
	public const FAILED_ATTEMPT = 2;
	public const ENGINE_TIME_US = 3;
	public const CONVERT_TIME_US = 4;
	public const CHUNK_TIME_US = 5;
	public const RETRIES = 6;
	public const INIT_TIME_US = 7;
	public const INIT_COUNT = 8;
	public const SUBCHUNKS = 9;

	private string $path = "";

	public function __construct(string $path = ""){
		$this->path = $path;
	}

	public function setPath(string $path) : void{
		$this->path = $path;
	}

	public function add(int $key, int $amount = 1) : void{
		if($this->path === ""){
			return;
		}
		$this->append($key . " " . $amount . "\n");
	}

	/**
	 * Reads only the lines appended after $offset.
	 * @return array{counts: array<int, int>, offset: int}
	 */
	public function snapshotFrom(int $offset) : array{
		if($this->path === "" || !is_file($this->path)){
			return ["counts" => [], "offset" => 0];
		}
		$handle = @fopen($this->path, "r");
		if($handle === false){
			return ["counts" => [], "offset" => $offset];
		}
		flock($handle, LOCK_EX);
		$size = fstat($handle)["size"] ?? 0;
		if($offset > $size){
			$offset = 0;
		}
		fseek($handle, $offset);
		$counts = [];
		while(($line = fgets($handle)) !== false){
			$parts = explode(" ", trim($line));
			if(count($parts) !== 2){
				continue;
			}
			$key = (int) $parts[0];
			$counts[$key] = ($counts[$key] ?? 0) + (int) $parts[1];
		}
		$end = ftell($handle);
		flock($handle, LOCK_UN);
		fclose($handle);
		return ["counts" => $counts, "offset" => $end === false ? $offset : $end];
	}

	/** @return array<int, int> */
	public function snapshot() : array{
		return $this->snapshotFrom(0)["counts"];
	}

	public function get(int $key) : int{
		$snap = $this->snapshot();
		return $snap[$key] ?? 0;
	}

	public function reset() : void{
		if($this->path !== ""){
			@file_put_contents($this->path, "");
		}
	}

	/**
	 * Drops every line before $offset. Lines appended after $offset stay in
	 * the file, so concurrent worker writes are never lost.
	 */
	public function trimToOffset(int $offset) : void{
		if($this->path === "" || $offset <= 0 || !is_file($this->path)){
			return;
		}
		$read = @fopen($this->path, "r");
		if($read === false){
			return;
		}
		flock($read, LOCK_EX);
		$size = fstat($read)["size"] ?? 0;
		if($offset >= $size){
			flock($read, LOCK_UN);
			fclose($read);
			$this->reset();
			return;
		}
		fseek($read, $offset);
		$rest = stream_get_contents($read);
		flock($read, LOCK_UN);
		fclose($read);
		if($rest === false || $rest === ""){
			return;
		}
		$write = @fopen($this->path, "w");
		if($write === false){
			return;
		}
		flock($write, LOCK_EX);
		fwrite($write, $rest);
		flock($write, LOCK_UN);
		fclose($write);
	}

	private function append(string $line) : void{
		$handle = @fopen($this->path, "a");
		if($handle === false || !is_resource($handle)){
			return;
		}
		flock($handle, LOCK_EX);
		fwrite($handle, $line);
		flock($handle, LOCK_UN);
		fclose($handle);
	}

}
