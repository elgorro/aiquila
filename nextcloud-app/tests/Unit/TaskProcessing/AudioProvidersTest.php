<?php

namespace OCA\AIquila\Tests\Unit\TaskProcessing;

use OCA\AIquila\Service\AudioLimits;
use OCA\AIquila\Service\AudioService;
use OCA\AIquila\Service\Provider\LLMProviderFactory;
use OCA\AIquila\Service\Provider\LLMProviderInterface;
use OCA\AIquila\Service\Provider\ProviderSettingsSchema;
use OCA\AIquila\TaskProcessing\AudioToAudioChatProvider;
use OCA\AIquila\TaskProcessing\AudioToAudioTranslateProvider;
use OCA\AIquila\TaskProcessing\AudioToTextProvider;
use OCA\AIquila\TaskProcessing\ProviderResolver;
use OCA\AIquila\TaskProcessing\SubtitlesProvider;
use OCA\AIquila\TaskProcessing\TextToImageProvider;
use OCA\AIquila\TaskProcessing\TextToSpeechProvider;
use OCA\AIquila\TaskProcessing\Translation;
use OCP\Files\File;
use OCP\IL10N;
use OCP\L10N\IFactory;
use OCP\TaskProcessing\TaskTypes\AudioToAudioChat;
use OCP\TaskProcessing\TaskTypes\AudioToText;
use OCP\TaskProcessing\TaskTypes\TextToImage;
use OCP\TaskProcessing\TaskTypes\TextToSpeech;
use PHPUnit\Framework\Constraint\Callback;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use OCA\AIquila\Service\UsageStatService;

class AudioProvidersTest extends TestCase {
    private const MP3 = "ID3\x03 raw bytes";
    private const WAV_AUDIO = "RIFF generated audio";

    private $factory;
    private ProviderResolver $resolver;

    protected function setUp(): void {
        $this->factory = $this->createStub(LLMProviderFactory::class);
        $this->resolver = new ProviderResolver($this->factory, $this->createStub(UsageStatService::class));
    }

    /**
     * The framework hands File nodes to process(), never raw bytes — every
     * Audio-typed input slot is resolved by Manager::fillInputFileData().
     */
    private function audioFile(string $name = 'memo.mp3', string $mime = 'audio/mpeg', int $size = 2048) {
        $file = $this->createStub(File::class);
        $file->method('getId')->willReturn(7);
        $file->method('getName')->willReturn($name);
        $file->method('fopen')->willReturnCallback(static function (): mixed {
            $handle = fopen('php://memory', 'w+b');
            fwrite($handle, self::MP3);
            rewind($handle);
            return $handle;
        });
        $file->method('getMimetype')->willReturn($mime);
        $file->method('getSize')->willReturn($size);
        return $file;
    }

    /**
     * The recording reaches the provider as a stream of the file, never as
     * its bytes in a string.
     */
    private function theRecording(): Callback {
        return $this->callback(static function (mixed $audio): bool {
            if (!is_resource($audio)) {
                return false;
            }
            rewind($audio);
            return stream_get_contents($audio) === self::MP3;
        });
    }

    /**
     * The given options, plus the progress callback every transcription
     * carries.
     *
     * @param array<string, mixed> $expected
     */
    private function optionsWith(array $expected): Callback {
        return $this->callback(static function (mixed $options) use ($expected): bool {
            if (!is_array($options) || !is_callable($options['onProgress'] ?? null)) {
                return false;
            }
            unset($options['onProgress']);
            return $options === $expected;
        });
    }

    /** @param array<string, bool> $capabilities */
    private function provider(array $capabilities, string $id = 'mistral', string $label = 'Mistral', bool $mock = false) {
        $provider = $mock ? $this->createMock(LLMProviderInterface::class) : $this->createStub(LLMProviderInterface::class);
        $provider->method('getId')->willReturn($id);
        $provider->method('getLabel')->willReturn($label);
        $provider->method('getCapabilities')->willReturn(ProviderSettingsSchema::capabilities($capabilities));
        $provider->method('isConfigured')->willReturn(true);
        return $provider;
    }

    private function serve($provider): void {
        $this->factory->method('getProviderForUser')->willReturn($provider);
        $this->factory->method('getProviderIdsForUser')->willReturn(['mistral']);
        $this->factory->method('getProviderById')->willReturnMap([['mistral', $provider]]);
    }

    private function audioToText(): AudioToTextProvider {
        return new AudioToTextProvider($this->resolver, new AudioService(new NullLogger()));
    }

    private function textToSpeech(): TextToSpeechProvider {
        return new TextToSpeechProvider($this->resolver, new AudioService(new NullLogger()));
    }

    private function textToImage(): TextToImageProvider {
        return new TextToImageProvider($this->resolver, new NullLogger());
    }

    private function voiceChat(): AudioToAudioChatProvider {
        return new AudioToAudioChatProvider($this->resolver, new AudioService(new NullLogger()));
    }

    private function l10n(): IL10N {
        $l10n = $this->createStub(IL10N::class);
        $l10n->method('t')->willReturnCallback(static fn (string $text, array $parameters = []): string => vsprintf($text, $parameters));
        return $l10n;
    }

    private function subtitles(): SubtitlesProvider {
        return new SubtitlesProvider($this->resolver, new AudioService(new NullLogger()), $this->l10n());
    }

    private function audioTranslate(): AudioToAudioTranslateProvider {
        $l10nFactory = $this->createStub(IFactory::class);
        $l10nFactory->method('getLanguages')->willReturn([
            'commonLanguages' => [['code' => 'en', 'name' => 'English'], ['code' => 'de', 'name' => 'Deutsch']],
            'otherLanguages' => [],
        ]);
        return new AudioToAudioTranslateProvider(
            $this->resolver,
            new AudioService(new NullLogger()),
            new Translation($l10nFactory, $this->l10n(), $this->createStub(UsageStatService::class)),
        );
    }

    private static function noop(): callable {
        return static fn (float $progress): bool => true;
    }

    // ── Identity ────────────────────────────────────────────────────────────

    public function testProviderIdsAndTaskTypesAreTheOnesNextcloudRegisters(): void {
        $this->assertSame('aiquila:audio2text', $this->audioToText()->getId());
        $this->assertSame(AudioToText::ID, $this->audioToText()->getTaskTypeId());
        $this->assertSame('core:audio2text', $this->audioToText()->getTaskTypeId());

        $this->assertSame('aiquila:text2speech', $this->textToSpeech()->getId());
        $this->assertSame(TextToSpeech::ID, $this->textToSpeech()->getTaskTypeId());
        $this->assertSame('core:text2speech', $this->textToSpeech()->getTaskTypeId());

        $this->assertSame('aiquila:text2image', $this->textToImage()->getId());
        $this->assertSame(TextToImage::ID, $this->textToImage()->getTaskTypeId());
        $this->assertSame('core:text2image', $this->textToImage()->getTaskTypeId());

        $this->assertSame('aiquila:audio2audio:chat', $this->voiceChat()->getId());
        $this->assertSame(AudioToAudioChat::ID, $this->voiceChat()->getTaskTypeId());
        $this->assertSame('core:audio2audio:chat', $this->voiceChat()->getTaskTypeId());

        // Nextcloud 35+: spelled out, so compared against the literal ids.
        $this->assertSame('aiquila:audio2text:subtitles', $this->subtitles()->getId());
        $this->assertSame('core:audio2text:subtitles', $this->subtitles()->getTaskTypeId());
        $this->assertSame('aiquila:audio2audio:translate', $this->audioTranslate()->getId());
        $this->assertSame('core:audio2audio:translate', $this->audioTranslate()->getTaskTypeId());
    }

    public function testEveryModalityProviderOffersAProviderOverride(): void {
        $this->assertArrayHasKey('provider', $this->audioToText()->getOptionalInputShape());
        $this->assertArrayHasKey('provider', $this->textToSpeech()->getOptionalInputShape());
        $this->assertArrayHasKey('provider', $this->textToImage()->getOptionalInputShape());
        $this->assertArrayHasKey('provider', $this->voiceChat()->getOptionalInputShape());
        $this->assertArrayHasKey('provider', $this->subtitles()->getOptionalInputShape());
        $this->assertArrayHasKey('provider', $this->audioTranslate()->getOptionalInputShape());
    }

    public function testVoiceChatDeclaresMemoriesSoTheAssistantSendsThem(): void {
        $this->assertArrayHasKey('memories', $this->voiceChat()->getOptionalInputShape());
    }

    // ── Transcription ───────────────────────────────────────────────────────

    public function testTranscriptionPassesTheFileThroughAndReturnsTheText(): void {
        $provider = $this->provider(['audio_in' => true], mock: true);
        $provider->expects($this->once())
            ->method('transcribeAudio')
            ->with($this->theRecording(), 'audio/mpeg', 'memo.mp3', 'alice', $this->optionsWith(['language' => 'de']))
            ->willReturn(['response' => 'Guten Morgen.']);
        $this->serve($provider);

        $result = $this->audioToText()->process(
            'alice',
            ['input' => $this->audioFile(), 'language' => 'de'],
            self::noop(),
        );

        $this->assertSame(['output' => 'Guten Morgen.'], $result);
    }

    public function testTranscriptionOmitsTheLanguageOptionWhenNoneWasGiven(): void {
        $provider = $this->provider(['audio_in' => true], mock: true);
        $provider->expects($this->once())
            ->method('transcribeAudio')
            ->with($this->theRecording(), 'audio/mpeg', 'memo.mp3', 'alice', $this->optionsWith([]))
            ->willReturn(['response' => 'Hello.']);
        $this->serve($provider);

        $this->audioToText()->process('alice', ['input' => $this->audioFile()], self::noop());
    }

    public function testTranscriptionWithSpeakersReturnsLabelledSegmentsAsJson(): void {
        $provider = $this->provider(['audio_in' => true], mock: true);
        $provider->expects($this->once())
            ->method('transcribeAudio')
            ->with($this->theRecording(), 'audio/mpeg', 'memo.mp3', 'alice', $this->optionsWith([
                'timestamps' => true,
                'diarize' => true,
                'contextBias' => ['Northwind', 'Alder Creek Design', 'Quillara'],
            ]))
            ->willReturn(['response' => 'Hi. Hello, Ana.', 'segments' => [
                ['start' => 0.0, 'end' => 0.5, 'text' => ' Hi.', 'speaker' => 'speaker_1'],
                ['start' => 0.5, 'end' => 1.75, 'text' => ' Hello, Ana.', 'speaker' => 'speaker_2'],
            ]]);
        $this->serve($provider);

        $result = $this->audioToText()->process('alice', [
            'input' => $this->audioFile(),
            'diarize' => 'yes',
            'context_bias' => "Northwind\nAlder Creek Design, Quillara\nNorthwind",
        ], self::noop());

        $this->assertSame('Hi. Hello, Ana.', $result['output']);
        $this->assertSame([
            ['start' => 0.0, 'end' => 0.5, 'text' => 'Hi.', 'speaker' => 'speaker_1'],
            ['start' => 0.5, 'end' => 1.75, 'text' => 'Hello, Ana.', 'speaker' => 'speaker_2'],
        ], json_decode($result['segments'], true));
    }

    /** A backend that cannot tell speakers apart still yields the timings. */
    public function testTranscriptionWithTimestampsOnlyLeavesSpeakersOut(): void {
        $provider = $this->provider(['audio_in' => true], mock: true);
        $provider->expects($this->once())
            ->method('transcribeAudio')
            ->with($this->anything(), 'audio/mpeg', 'memo.mp3', 'alice', $this->optionsWith(['timestamps' => true]))
            ->willReturn(['response' => 'Hello.', 'segments' => [['start' => 1.0, 'end' => 2.0, 'text' => 'Hello.']]]);
        $this->serve($provider);

        $result = $this->audioToText()->process('alice', ['input' => $this->audioFile(), 'timestamps' => 'yes', 'diarize' => 'no'], self::noop());

        $this->assertSame('[{"start":1.0,"end":2.0,"text":"Hello."}]', $result['segments']);
    }

    public function testTranscriptionOffersTheSegmentsOutputAndOffToggles(): void {
        $provider = $this->audioToText();
        $this->assertSame(['segments'], array_keys($provider->getOptionalOutputShape()));
        $this->assertSame(['timestamps' => 'no', 'diarize' => 'no'], $provider->getOptionalInputShapeDefaults());
        $values = array_map(static fn ($v) => $v->getValue(), $provider->getOptionalInputShapeEnumValues()['diarize']);
        $this->assertSame(['no', 'yes'], $values);
    }

    /**
     * Transcription endpoints read the container from the filename, so a
     * recording stored without a usable extension gets one from its MIME type.
     */
    public function testTranscriptionNamesTheUploadFromTheMimeTypeWhenTheFileHasNoExtension(): void {
        $provider = $this->provider(['audio_in' => true], mock: true);
        $provider->expects($this->once())
            ->method('transcribeAudio')
            ->with($this->theRecording(), 'audio/ogg', 'voice-message.ogg', null, $this->optionsWith([]))
            ->willReturn(['response' => 'Hi.']);
        $this->serve($provider);

        $this->audioToText()->process(
            null,
            ['input' => $this->audioFile('voice-message', 'audio/ogg')],
            self::noop(),
        );
    }

    public function testTranscriptionRejectsAnUnsupportedContainerBeforeCallingTheProvider(): void {
        $provider = $this->provider(['audio_in' => true], mock: true);
        $provider->expects($this->never())->method('transcribeAudio');
        $this->serve($provider);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('Unsupported audio format: audio/aiff');
        $this->audioToText()->process('alice', ['input' => $this->audioFile('memo.aiff', 'audio/aiff')], self::noop());
    }

    public function testTranscriptionRejectsAnOversizedRecording(): void {
        $this->serve($this->provider(['audio_in' => true]));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('The audio file is too large. Maximum is 512 MB.');
        $this->audioToText()->process(
            'alice',
            ['input' => $this->audioFile('memo.mp3', 'audio/mpeg', AudioLimits::MAX_BYTES + 1)],
            self::noop(),
        );
    }

    public function testTranscriptionWithoutAnAudioFileFails(): void {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('No audio file provided');
        $this->audioToText()->process('alice', ['input' => 'not a file'], self::noop());
    }

    public function testTranscriptionSurfacesTheProviderError(): void {
        $provider = $this->provider(['audio_in' => true]);
        $provider->method('transcribeAudio')->willReturn(['error' => 'Rate limit exceeded.']);
        $this->serve($provider);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('Rate limit exceeded.');
        $this->audioToText()->process('alice', ['input' => $this->audioFile()], self::noop());
    }

    public function testTranscriptionRefusesAProviderWithoutTheCapability(): void {
        $provider = $this->provider(['vision' => true], 'anthropic', 'Claude (Anthropic)', mock: true);
        $provider->expects($this->never())->method('transcribeAudio');
        $this->factory->method('getProviderForUser')->willReturn($provider);
        $this->factory->method('getProviderIdsForUser')->willReturn(['anthropic']);
        $this->factory->method('getProviderById')->willReturnMap([['anthropic', $provider]]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('Claude (Anthropic) cannot transcribe audio');
        $this->audioToText()->process('alice', ['input' => $this->audioFile()], self::noop());
    }

    // ── Speech ──────────────────────────────────────────────────────────────

    /** The task type names the slot `speech`, not `output`, and it carries bytes. */
    public function testSpeechIsReturnedAsRawBytesUnderTheSpeechKey(): void {
        $provider = $this->provider(['audio_out' => true], mock: true);
        $provider->expects($this->once())
            ->method('synthesizeSpeech')
            ->with('Read this out.', 'alice', ['voice' => 'alloy'])
            ->willReturn(['audio' => self::WAV_AUDIO, 'mimeType' => 'audio/mpeg']);
        $this->serve($provider);

        $result = $this->textToSpeech()->process(
            'alice',
            ['input' => 'Read this out.', 'voice' => 'alloy'],
            self::noop(),
        );

        $this->assertSame(['speech' => self::WAV_AUDIO], $result);
    }

    public function testSpeechRejectsBlankInput(): void {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('No input text provided');
        $this->textToSpeech()->process('alice', ['input' => '   '], self::noop());
    }

    // ── Image generation ────────────────────────────────────────────────────

    public function testImageGenerationClampsTheRequestedCount(): void {
        $provider = $this->provider(['image_out' => true], mock: true);
        $provider->expects($this->once())
            ->method('generateImages')
            ->with('an orange cat', TextToImageProvider::MAX_IMAGES, 'alice')
            ->willReturn(['images' => ['png-one'], 'mimeType' => 'image/png']);
        $this->serve($provider);

        $result = $this->textToImage()->process(
            'alice',
            ['input' => 'an orange cat', 'numberOfImages' => 99],
            self::noop(),
        );

        $this->assertSame(['images' => ['png-one']], $result);
    }

    public function testImageGenerationFallsBackToOneForANonNumericCount(): void {
        $provider = $this->provider(['image_out' => true], mock: true);
        $provider->expects($this->once())
            ->method('generateImages')
            ->with('a blue door', 1, 'alice')
            ->willReturn(['images' => ['png-one'], 'mimeType' => 'image/png']);
        $this->serve($provider);

        $this->textToImage()->process('alice', ['input' => 'a blue door', 'numberOfImages' => 'lots'], self::noop());
    }

    public function testImageGenerationFailsWhenNothingCameBack(): void {
        $provider = $this->provider(['image_out' => true]);
        $provider->method('generateImages')->willReturn(['images' => [], 'mimeType' => 'image/png']);
        $this->serve($provider);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('No images were generated.');
        $this->textToImage()->process('alice', ['input' => 'a blue door'], self::noop());
    }

    // ── Voice chat ──────────────────────────────────────────────────────────

    public function testVoiceChatChainsTranscriptionChatAndSpeech(): void {
        $provider = $this->provider(['audio_in' => true, 'audio_out' => true], mock: true);
        $provider->expects($this->once())
            ->method('transcribeAudio')
            ->willReturn(['response' => 'What is the weather?']);
        $provider->expects($this->once())
            ->method('chat')
            ->with(
                [
                    ['role' => 'user', 'content' => 'Hello'],
                    ['role' => 'assistant', 'content' => 'Hi there'],
                    ['role' => 'user', 'content' => 'What is the weather?'],
                ],
                'Be brief.',
                'alice',
            )
            ->willReturn(['response' => 'Sunny.']);
        $provider->expects($this->once())
            ->method('synthesizeSpeech')
            ->with('Sunny.', 'alice')
            ->willReturn(['audio' => self::WAV_AUDIO, 'mimeType' => 'audio/mpeg']);
        $this->serve($provider);

        $result = $this->voiceChat()->process(
            'alice',
            [
                'input' => $this->audioFile(),
                'system_prompt' => 'Be brief.',
                'history' => ['Hello', 'Hi there'],
            ],
            self::noop(),
        );

        $this->assertSame([
            'input_transcript' => 'What is the weather?',
            'output' => self::WAV_AUDIO,
            'output_transcript' => 'Sunny.',
        ], $result);
    }

    public function testVoiceChatStopsWhenNothingWasTranscribed(): void {
        $provider = $this->provider(['audio_in' => true, 'audio_out' => true], mock: true);
        $provider->method('transcribeAudio')->willReturn(['response' => '  ']);
        $provider->expects($this->never())->method('chat');
        $this->serve($provider);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('Nothing could be transcribed from this recording.');
        $this->voiceChat()->process('alice', ['input' => $this->audioFile()], self::noop());
    }

    public function testVoiceChatRefusesAProviderThatCanOnlyTranscribe(): void {
        $provider = $this->provider(['audio_in' => true], 'local', 'Local model', mock: true);
        $provider->expects($this->never())->method('transcribeAudio');
        $this->factory->method('getProviderForUser')->willReturn($provider);
        $this->factory->method('getProviderIdsForUser')->willReturn(['local']);
        $this->factory->method('getProviderById')->willReturnMap([['local', $provider]]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('Local model cannot generate speech');
        $this->voiceChat()->process('alice', ['input' => $this->audioFile()], self::noop());
    }

    // ── Subtitles ───────────────────────────────────────────────────────────

    public function testSubtitlesAskForTimestampsAndDefaultToSubRip(): void {
        $provider = $this->provider(['audio_in' => true], mock: true);
        $provider->expects($this->once())
            ->method('transcribeAudio')
            ->with($this->theRecording(), 'video/mp4', 'talk.mp4', 'alice', $this->optionsWith(['timestamps' => true]))
            ->willReturn(['response' => 'Hello there.', 'segments' => [
                ['start' => 0.0, 'end' => 1.5, 'text' => ' Hello'],
                ['start' => 1.5, 'end' => 2.25, 'text' => ' there.'],
            ]]);
        $this->serve($provider);

        $result = $this->subtitles()->process('alice', ['input' => $this->audioFile('talk.mp4', 'video/mp4')], self::noop());

        $this->assertSame(
            "1\n00:00:00,000 --> 00:00:01,500\nHello\n\n2\n00:00:01,500 --> 00:00:02,250\nthere.\n",
            $result['output'],
        );
    }

    public function testSubtitlesCanBeWebVtt(): void {
        $provider = $this->provider(['audio_in' => true]);
        $provider->method('transcribeAudio')->willReturn(['response' => 'Hi', 'segments' => [
            ['start' => 3.0, 'end' => 4.0, 'text' => 'Hi'],
        ]]);
        $this->serve($provider);

        $result = $this->subtitles()->process('alice', ['input' => $this->audioFile(), 'format' => 'vtt'], self::noop());

        $this->assertSame("WEBVTT\n\n00:00:03.000 --> 00:00:04.000\nHi\n", $result['output']);
    }

    public function testSubtitlesCanNameTheSpeakers(): void {
        $provider = $this->provider(['audio_in' => true], mock: true);
        $provider->expects($this->once())
            ->method('transcribeAudio')
            ->with($this->anything(), $this->anything(), $this->anything(), 'alice', $this->optionsWith(['timestamps' => true, 'diarize' => true]))
            ->willReturn(['response' => 'Hi. Hello.', 'segments' => [
                ['start' => 0.0, 'end' => 1.0, 'text' => 'Hi.', 'speaker' => 'speaker_1'],
                ['start' => 1.0, 'end' => 2.0, 'text' => 'Hello.', 'speaker' => 'speaker_2'],
            ]]);
        $this->serve($provider);

        $result = $this->subtitles()->process('alice', ['input' => $this->audioFile(), 'format' => 'vtt', 'diarize' => 'yes'], self::noop());

        $this->assertSame(
            "WEBVTT\n\n00:00:00.000 --> 00:00:01.000\n<v Speaker 1>Hi.\n\n00:00:01.000 --> 00:00:02.000\n<v Speaker 2>Hello.\n",
            $result['output'],
        );
    }

    public function testSubtitlesDoNotAskForSpeakersByDefault(): void {
        $subtitles = $this->subtitles();
        $values = array_map(static fn ($v) => $v->getValue(), $subtitles->getOptionalInputShapeEnumValues()['diarize']);
        $this->assertSame(['no', 'yes'], $values);
        $this->assertSame('no', $subtitles->getOptionalInputShapeDefaults()['diarize']);

        $provider = $this->provider(['audio_in' => true], mock: true);
        $provider->expects($this->once())
            ->method('transcribeAudio')
            ->with($this->anything(), $this->anything(), $this->anything(), 'alice', $this->callback(static fn (array $o): bool => !isset($o['diarize'])))
            ->willReturn(['response' => 'Hi', 'segments' => [['start' => 0.0, 'end' => 1.0, 'text' => 'Hi']]]);
        $this->serve($provider);
        $subtitles->process('alice', ['input' => $this->audioFile(), 'diarize' => 'no'], self::noop());
    }

    public function testSubtitlesFormatDefaultsToAnOfferedValue(): void {
        $subtitles = $this->subtitles();
        $values = array_map(static fn ($v) => $v->getValue(), $subtitles->getOptionalInputShapeEnumValues()['format']);
        $this->assertSame(['srt', 'vtt'], $values);
        $this->assertSame('srt', $subtitles->getOptionalInputShapeDefaults()['format']);
    }

    public function testSubtitlesFailClearlyWhenTheBackendReturnsNoTimings(): void {
        $provider = $this->provider(['audio_in' => true], 'local', 'Local model');
        $provider->method('transcribeAudio')->willReturn(['response' => 'Hello', 'segments' => []]);
        $this->factory->method('getProviderForUser')->willReturn($provider);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('Local model returned no timestamps');
        $this->subtitles()->process('alice', ['input' => $this->audioFile()], self::noop());
    }

    public function testSubtitlesRefuseAProviderThatCannotTranscribe(): void {
        $provider = $this->provider([], 'anthropic', 'Anthropic', mock: true);
        $provider->expects($this->never())->method('transcribeAudio');
        $this->factory->method('getProviderForUser')->willReturn($provider);
        $this->factory->method('getProviderIdsForUser')->willReturn(['anthropic']);
        $this->factory->method('getProviderById')->willReturnMap([['anthropic', $provider]]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('Anthropic cannot transcribe audio');
        $this->subtitles()->process('alice', ['input' => $this->audioFile()], self::noop());
    }

    // ── Audio translation ───────────────────────────────────────────────────

    public function testAudioTranslationChainsTranscriptionTranslationAndSpeech(): void {
        $provider = $this->provider(['audio_in' => true, 'audio_out' => true], mock: true);
        $provider->expects($this->once())
            ->method('transcribeAudio')
            ->with($this->theRecording(), 'audio/mpeg', 'memo.mp3', 'alice', $this->optionsWith(['language' => 'en']))
            ->willReturn(['response' => 'Good morning.']);
        $provider->expects($this->once())
            ->method('ask')
            ->with($this->stringContains("from English to Deutsch. Return only the translated text, nothing else:\n\nGood morning."))
            ->willReturn(['response' => 'Guten Morgen.']);
        $provider->expects($this->once())
            ->method('synthesizeSpeech')
            ->with('Guten Morgen.', 'alice')
            ->willReturn(['audio' => self::WAV_AUDIO, 'mimeType' => 'audio/mpeg']);
        $this->serve($provider);

        $result = $this->audioTranslate()->process(
            'alice',
            ['input' => $this->audioFile(), 'origin_language' => 'en', 'target_language' => 'de'],
            self::noop(),
        );

        $this->assertSame(['audio_output' => self::WAV_AUDIO], $result);
    }

    public function testAudioTranslationDetectsTheOriginByDefault(): void {
        $translate = $this->audioTranslate();
        $this->assertSame('detect_language', $translate->getInputShapeDefaults()['origin_language']);

        $provider = $this->provider(['audio_in' => true, 'audio_out' => true], mock: true);
        $provider->expects($this->once())
            ->method('transcribeAudio')
            ->with($this->anything(), $this->anything(), $this->anything(), 'alice', $this->optionsWith([]))
            ->willReturn(['response' => 'Bonjour.']);
        $provider->expects($this->once())
            ->method('ask')
            ->with($this->stringStartsWith('Translate the following text to Deutsch.'))
            ->willReturn(['response' => 'Hallo.']);
        $provider->method('synthesizeSpeech')->willReturn(['audio' => self::WAV_AUDIO, 'mimeType' => 'audio/mpeg']);
        $this->serve($provider);

        $translate->process(
            'alice',
            ['input' => $this->audioFile(), 'origin_language' => 'detect_language', 'target_language' => 'de'],
            self::noop(),
        );
    }

    public function testAudioTranslationStopsWhenNothingWasTranscribed(): void {
        $provider = $this->provider(['audio_in' => true, 'audio_out' => true], mock: true);
        $provider->method('transcribeAudio')->willReturn(['response' => '']);
        $provider->expects($this->never())->method('ask');
        $provider->expects($this->never())->method('synthesizeSpeech');
        $this->serve($provider);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('Nothing could be transcribed from this recording.');
        $this->audioTranslate()->process('alice', ['input' => $this->audioFile(), 'target_language' => 'de'], self::noop());
    }

    public function testAudioTranslationRefusesAProviderThatCanOnlyTranscribe(): void {
        $provider = $this->provider(['audio_in' => true], 'local', 'Local model', mock: true);
        $provider->expects($this->never())->method('transcribeAudio');
        $this->factory->method('getProviderForUser')->willReturn($provider);
        $this->factory->method('getProviderIdsForUser')->willReturn(['local']);
        $this->factory->method('getProviderById')->willReturnMap([['local', $provider]]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('Local model cannot generate speech');
        $this->audioTranslate()->process('alice', ['input' => $this->audioFile(), 'target_language' => 'de'], self::noop());
    }

    public function testAudioTranslationNeedsATargetLanguage(): void {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('No target language provided');
        $this->audioTranslate()->process('alice', ['input' => $this->audioFile()], self::noop());
    }
}
