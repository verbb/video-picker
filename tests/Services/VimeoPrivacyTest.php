<?php

declare(strict_types=1);

use verbb\videopicker\fields\VideoPickerField;
use verbb\videopicker\sources\Vimeo;

class VimeoPrivacyFixture extends Vimeo
{
    public static string $view = '';

    public function isConfigured(): bool { return true; }
    public function isConnected(): bool { return true; }

    public function request(string $method = 'GET', string $uri = '', array $options = []): mixed
    {
        $data = ['uri' => '/videos/262262262', 'name' => 'Fixture', 'link' => 'https://vimeo.com/262262262', 'duration' => 60, 'privacy' => ['view' => self::$view]];

        return $uri === 'me/videos' ? ['data' => [$data]] : $data;
    }
}

it('knows which Vimeo privacy settings make a video private', function(string $view, bool $private) {
    VimeoPrivacyFixture::$view = $view;
    $vimeo = new VimeoPrivacyFixture(['handle' => 'vimeoPrivacy' . bin2hex(random_bytes(4)), 'clientId' => 'fixture', 'clientSecret' => 'fixture']);
    $field = new VideoPickerField(['publicOnly' => true]);

    try {
        foreach ([$vimeo->getVideoById('262262262'), $vimeo->getVideos('uploads')['videos'][0]] as $video) {
            expect($video->private)->toBe($private)
                ->and($field->applyExplorerVideoPolicy([$video]))->toHaveCount($private ? 0 : 1);

            if ($private) {
                expect($field->selectionPolicyError($video))->toContain('Private videos are not allowed');
            } else {
                expect($field->selectionPolicyError($video))->toBeNull();
            }
        }
    } finally {
        $vimeo->clearLocalCache();
    }
})->with([
    // Shown as "Company only" on Vimeo.
    'team' => ['team', true],
    'nobody' => ['nobody', true],
    'contacts' => ['contacts', true],
    'users' => ['users', true],
    'password' => ['password', true],
    'disable' => ['disable', true],
    'anybody' => ['anybody', false],
    // Anyone with the link can watch these.
    'unlisted' => ['unlisted', false],
]);
