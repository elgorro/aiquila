<?php

namespace OCA\AIquila\Tests\Unit;

use OCA\AIquila\Service\Provider\TranscriptSegments;
use PHPUnit\Framework\TestCase;

class TranscriptSegmentsTest extends TestCase {
    /**
     * Voxtral Transcribe 3 can return diarized segments that overlap when two
     * speakers talk at once. Both stay, ordered by start; equal starts keep
     * the response's order.
     */
    public function testKeepsOverlappingSegmentsOrderedByStart(): void {
        $this->assertSame([
            ['start' => 0.0, 'end' => 2.0, 'text' => 'So the plan is', 'speaker' => 'speaker_1'],
            ['start' => 1.2, 'end' => 1.8, 'text' => 'Right.', 'speaker' => 'speaker_2'],
            ['start' => 1.2, 'end' => 3.0, 'text' => 'Wait.', 'speaker' => 'speaker_3'],
            ['start' => 2.0, 'end' => 4.0, 'text' => 'to ship Friday.', 'speaker' => 'speaker_1'],
        ], TranscriptSegments::parse([
            ['text' => 'So the plan is', 'start' => 0.0, 'end' => 2.0, 'speaker_id' => 'speaker_1'],
            ['text' => 'to ship Friday.', 'start' => 2.0, 'end' => 4.0, 'speaker_id' => 'speaker_1'],
            ['text' => 'Right.', 'start' => 1.2, 'end' => 1.8, 'speaker_id' => 'speaker_2'],
            ['text' => 'Wait.', 'start' => 1.2, 'end' => 3.0, 'speaker_id' => 'speaker_3'],
        ]));
    }

    public function testDropsSegmentsWithoutTimes(): void {
        $this->assertSame(
            [['start' => 1.0, 'end' => 2.0, 'text' => 'kept']],
            TranscriptSegments::parse([
                ['text' => 'no times', 'start' => null, 'end' => null],
                ['text' => 'kept', 'start' => 1, 'end' => 2],
                'not a segment',
            ]),
        );
    }
}
