<?php

declare(strict_types=1);

use Tests\Support\AdminUser;
use Tests\Support\NonAdminUser;
use verbb\videopicker\VideoPicker;

describe('Video Picker sidebar item', function() {
    it('is left out for users who can’t open any page in the section', function(array $permissions) {
        NonAdminUser::loginWithPermissions($permissions);

        expect(VideoPicker::$plugin->getCpNavItem())->toBeNull();
    })->with([
        'Access Video Picker' => [['accessPlugin-video-picker']],
        'Access Video Picker and Explore videos' => [['accessPlugin-video-picker', 'videoPicker-explore']],
    ]);

    it('links users with Sources to the source list', function() {
        NonAdminUser::loginWithPermissions(['accessPlugin-video-picker', 'videoPicker-sources']);
        $nav = VideoPicker::$plugin->getCpNavItem();

        expect($nav['url'] ?? null)->toBe('video-picker')
            ->and(array_keys($nav['subnav'] ?? []))->toBe(['sources']);
    });

    it('shows admins the source list and settings', function() {
        AdminUser::login();

        expect(array_keys(VideoPicker::$plugin->getCpNavItem()['subnav'] ?? []))->toBe(['sources', 'settings']);
    });
});
