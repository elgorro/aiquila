<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Listener;

/**
 * Shared helpers for the TaskProcessing notification listeners. Using classes must
 * inject OCP\TaskProcessing\IManager as $taskProcessingManager and
 * AppSettings as $config.
 */
trait TaskListenerTrait {
    use AiquilaTaskTrait;

    private static array $typeLabels = [
        'core:text2text' => 'Text generation',
        'core:text2text:summary' => 'Summarization',
        'core:text2text:headline' => 'Headline generation',
        'core:text2text:topics' => 'Topic extraction',
        'core:text2text:translate' => 'Translation',
        'core:text2text:proofread' => 'Proofreading',
        'core:text2text:reformulate' => 'Reformulation',
        'core:text2text:formalize' => 'Formalization',
        'core:text2text:simplify' => 'Simplification',
        'core:text2text:change-tone' => 'Tone adjustment',
        'core:text2text:improve' => 'Improvement',
        'core:image2text' => 'Image analysis',
        'core:analyze-images' => 'Multi-image analysis',
        'core:audio2text' => 'Transcription',
        'core:audio2text:subtitles' => 'Subtitles',
        'core:text2speech' => 'Speech generation',
        'core:audio2audio:chat' => 'Voice chat',
        'core:audio2audio:translate' => 'Audio translation',
    ];

    /**
     * AIquila registers TaskProcessing providers but never schedules a task, so
     * every task it could notify about was started by another app that usually
     * shows the result itself. Notifying is therefore a personal opt-in rather
     * than a default.
     */
    private function notificationsEnabled(string $userId, string $key, string $default): bool {
        return $this->config->getUserValue($userId, 'aiquila', $key, $default) === '1';
    }

    public static function getTaskTypeLabel(string $taskTypeId): string {
        if (isset(self::$typeLabels[$taskTypeId])) {
            return self::$typeLabels[$taskTypeId];
        }

        $parts = explode(':', $taskTypeId);
        return ucfirst(end($parts));
    }
}
