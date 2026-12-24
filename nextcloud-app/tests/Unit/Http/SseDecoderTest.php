<?php

namespace OCA\AIquila\Tests\Unit\Http;

use OCA\AIquila\Http\SseDecoder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Event stream interpretation per the WHATWG HTML standard, §9.2.6.
 */
class SseDecoderTest extends TestCase {

    public function testAnEventIsDispatchedOnlyByTheBlankLineAfterIt(): void {
        $decoder = new SseDecoder();

        $this->assertSame([], $decoder->feed("event: ping\ndata: {\"a\":1}\n"));
        $this->assertSame([['event' => 'ping', 'data' => '{"a":1}']], $decoder->feed("\n"));
    }

    public function testCommentsIdsAndRetriesAreSkippedAndDataLinesJoin(): void {
        $events = (new SseDecoder())->feed(": comment\nid: 4\nretry: 10\ndata: one\ndata:two\n\n");

        $this->assertSame([['event' => '', 'data' => "one\ntwo"]], $events);
    }

    public function testAnEventWithoutDataIsNotDispatchedAndItsNameDoesNotLeak(): void {
        $events = (new SseDecoder())->feed("event: lonely\n\ndata: x\n\n");

        $this->assertSame([['event' => '', 'data' => 'x']], $events);
    }

    /** CRLF, LF and bare CR all end a line; an LF after a trailing CR belongs to it. */
    public function testEveryLineEndingWorksEvenSplitAcrossChunks(): void {
        $decoder = new SseDecoder();
        $events = [];
        foreach (["data: a\r", "\n\r", "\ndata: b\r\rdata: c\n\n"] as $chunk) {
            array_push($events, ...$decoder->feed($chunk));
        }

        $this->assertSame([
            ['event' => '', 'data' => 'a'],
            ['event' => '', 'data' => 'b'],
            ['event' => '', 'data' => 'c'],
        ], $events);
    }

    /** Nothing follows the last CR, so it must not be held back for an LF. */
    public function testTheLastEventOfAStreamWithCrLineEndingsIsDispatched(): void {
        $this->assertSame(
            [['event' => '', 'data' => 'a'], ['event' => '', 'data' => 'b']],
            (new SseDecoder())->feed("data: a\r\rdata: b\r\r"),
        );
    }

    public function testAnEmptyChunkInsideACrlfDoesNotAddABlankLine(): void {
        $decoder = new SseDecoder();

        $this->assertSame([], $decoder->feed("data: a\r"));
        $this->assertSame([], $decoder->feed(''));
        $this->assertSame([], $decoder->feed("\ndata: b\r\n"));
        $this->assertSame([['event' => '', 'data' => "a\nb"]], $decoder->feed("\r\n"));
    }

    #[DataProvider('lineEndings')]
    public function testTheEventsAreTheSameWhereverTheStreamIsCut(string $eol): void {
        $stream = implode($eol, ['event: x', 'data: a', 'data: b', '', ': comment', 'data: c', '', '']);
        $expected = [['event' => 'x', 'data' => "a\nb"], ['event' => '', 'data' => 'c']];
        $length = strlen($stream);

        for ($first = 0; $first <= $length; $first++) {
            for ($second = $first; $second <= $length; $second++) {
                $decoder = new SseDecoder();
                $events = [
                    ...$decoder->feed(substr($stream, 0, $first)),
                    ...$decoder->feed(substr($stream, $first, $second - $first)),
                    ...$decoder->feed(substr($stream, $second)),
                ];
                $this->assertSame($expected, $events, "cut at $first and $second");
            }
        }
    }

    /** @return array<string, array{string}> */
    public static function lineEndings(): array {
        return ['LF' => ["\n"], 'CR' => ["\r"], 'CRLF' => ["\r\n"]];
    }

    public function testOnlyOneSpaceAfterTheColonIsDropped(): void {
        $this->assertSame([['event' => '', 'data' => ' padded']], (new SseDecoder())->feed("data:  padded\n\n"));
    }
}
