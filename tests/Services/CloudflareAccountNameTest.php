<?php

declare(strict_types=1);

use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use verbb\videopicker\sources\CloudflareStream;

/**
 * Cloudflare source whose Guzzle client never reaches the network. `acc403` answers `accounts/{id}`
 * like a Stream-only token does, `acc200` like a token that can read account details.
 */
function cloudflareAccountNameSource(string $accountId, string $handle): CloudflareStream
{
    return new class(['uid' => 'cloudflare-account-name-' . $accountId, 'handle' => $handle, 'accountId' => $accountId, 'apiToken' => 'fixture']) extends CloudflareStream {
        public static array $requests = [];

        public function getCredentialsProviderConfig(): array
        {
            $config = parent::getCredentialsProviderConfig();

            $config['handler'] = HandlerStack::create(function(RequestInterface $request) {
                $path = $request->getUri()->getPath();
                self::$requests[] = $path;

                if (str_ends_with($path, '/stream')) {
                    return Create::promiseFor(new Response(200, [], json_encode(['success' => true, 'errors' => [], 'result' => [
                        ['uid' => md5('one'), 'meta' => ['name' => 'One'], 'created' => '2026-01-01T00:00:00Z', 'requireSignedURLs' => false],
                    ]])));
                }

                if (str_ends_with($path, '/accounts/acc403')) {
                    return Create::promiseFor(new Response(403, [], json_encode(['success' => false, 'errors' => [['code' => 9109, 'message' => 'Unauthorized to access requested resource']], 'result' => null])));
                }

                return Create::promiseFor(new Response(200, [], json_encode(['success' => true, 'errors' => [], 'result' => ['id' => 'acc200', 'name' => 'Fixture Account']])));
            });

            return $config;
        }
    };
}

it('remembers an account name the API token cannot read', function() {
    // The account-name memo lasts one PHP request and is keyed by handle, so a second handle stands in for a later request.
    $first = cloudflareAccountNameSource('acc403', 'cfAccountName' . bin2hex(random_bytes(4)));
    $first->clearLocalCache();
    $first::$requests = [];

    try {
        expect($first->getVideos('videos', [], 12)['videos'][0]->authorName)->toBe('Cloudflare Stream')
            ->and($first::$requests)->toHaveCount(2);

        $first::$requests = [];
        $later = cloudflareAccountNameSource('acc403', 'cfAccountName' . bin2hex(random_bytes(4)));

        expect($later->getVideos('videos', [], 12)['videos'][0]->authorName)->toBe('Cloudflare Stream')
            ->and($later::$requests)->toBe([]);

        // Refresh clears the provider cache, so a token that gains access is picked up.
        $later->clearLocalCache();
        $retry = cloudflareAccountNameSource('acc403', 'cfAccountName' . bin2hex(random_bytes(4)));
        $retry->getVideos('videos', [], 12);

        expect($retry::$requests)->toContain('/client/v4/accounts/acc403');
    } finally {
        $first->clearLocalCache();
    }
});

it('still uses the account name when the API token can read it', function() {
    $source = cloudflareAccountNameSource('acc200', 'cfAccountName' . bin2hex(random_bytes(4)));
    $source->clearLocalCache();

    try {
        expect($source->getVideos('videos', [], 12)['videos'][0]->authorName)->toBe('Fixture Account');
    } finally {
        $source->clearLocalCache();
    }
});
