<?php

namespace OCA\AIquila\Tests\Unit\Migration;

use OCA\AIquila\Migration\RepairMistralTranscribeModel;
use OCP\IAppConfig;
use OCP\Migration\IOutput;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class RepairMistralTranscribeModelTest extends TestCase {
    private function run_(?string $stored, bool $expectDelete): void {
        $appConfig = $this->createMock(IAppConfig::class);
        $appConfig->expects($this->once())->method('hasKey')->with('aiquila', 'mistral_transcribe_model')->willReturn($stored !== null);
        $appConfig->method('getValueString')->willReturn($stored ?? '');
        $appConfig->expects($expectDelete ? $this->once() : $this->never())
            ->method('deleteKey')->with('aiquila', 'mistral_transcribe_model');

        (new RepairMistralTranscribeModel($appConfig, $this->createStub(LoggerInterface::class)))
            ->run($this->createStub(IOutput::class));
    }

    /** @return array<string, array{string}> */
    public static function deprecated(): array {
        return [
            'old default alias' => ['voxtral-mini-latest'],
            'Transcribe 2' => ['voxtral-mini-2602'],
            'Transcribe 2 canonical' => ['voxtral-mini-transcribe-26-02'],
            'retired 25.07' => ['voxtral-mini-2507'],
            'stored with whitespace' => [" voxtral-mini-latest\n"],
        ];
    }

    #[DataProvider('deprecated')]
    public function testRemovesADeprecatedModel(string $stored): void {
        $this->run_($stored, true);
    }

    /** @return array<string, array{string}> */
    public static function current(): array {
        return [
            'new default' => ['voxtral-mini-transcribe-3'],
            'pinned' => ['voxtral-mini-transcribe-3-0'],
            'small' => ['voxtral-small-transcribe-3'],
            'latest' => ['voxtral-mini-transcribe-latest'],
        ];
    }

    #[DataProvider('current')]
    public function testLeavesACurrentModelAlone(string $stored): void {
        $this->run_($stored, false);
    }

    public function testDoesNothingWhenNothingIsStored(): void {
        $this->run_(null, false);
    }
}
