<?php

declare(strict_types=1);

use craft\web\Response as WebResponse;
use Tests\Support\CpRequestContext;
use verbb\videopicker\VideoPicker;
use verbb\videopicker\controllers\AuthController;
use yii\web\BadRequestHttpException;

/**
 * Run the OAuth callback as the provider's redirect back to the site would, from another site, with Craft's cookies
 * using the given `SameSite` value. Returns the callback's response, or the exception it threw.
 */
function crossSiteOAuthCallback(?string $sameSite, array $query = [], string $fetchSite = 'cross-site'): mixed
{
    $general = Craft::$app->getConfig()->getGeneral();
    $originalSameSite = $general->sameSiteCookieValue;
    $originalRequest = Craft::$app->getRequest();
    $originalResponse = Craft::$app->getResponse();
    $query = array_merge(['state' => 'invalid-oauth-state-' . uniqid(), 'code' => 'unused-authorization-code'], $query);

    try {
        $general->sameSiteCookieValue = $sameSite;
        CpRequestContext::activate('actions/video-picker/auth/callback', 'GET', false);
        Craft::$app->set('response', new WebResponse());

        $request = Craft::$app->getRequest();
        $request->setUrl('/actions/video-picker/auth/callback?' . http_build_query($query));
        $request->setQueryParams($query);
        $request->getHeaders()->set('Sec-Fetch-Site', $fetchSite);

        return (new AuthController('auth', VideoPicker::$plugin))->runAction('callback');
    } catch (Throwable $e) {
        return $e;
    } finally {
        $general->sameSiteCookieValue = $originalSameSite;
        Craft::$app->set('request', $originalRequest);
        Craft::$app->set('response', $originalResponse);
    }
}

describe('OAuth callback with SameSite=Strict cookies', function() {
    it('reloads a cross-site callback from the site before touching the session', function() {
        $response = crossSiteOAuthCallback('Strict', ['state' => 'strict-state']);

        expect($response)->toBeInstanceOf(WebResponse::class)
            ->and($response->content)->toContain('http-equiv="refresh"')
            ->toContain('state=strict-state')
            ->toContain('verbbAuthSameSite=1');
    });

    it('processes the reloaded callback normally', function() {
        expect(crossSiteOAuthCallback('Strict', ['verbbAuthSameSite' => '1']))
            ->toBeInstanceOf(BadRequestHttpException::class);
    });

    it('processes a same-site callback normally', function() {
        expect(crossSiteOAuthCallback('Strict', [], 'same-origin'))
            ->toBeInstanceOf(BadRequestHttpException::class);
    });

    it('leaves callbacks alone when cookies use the default SameSite value', function(?string $sameSite) {
        expect(crossSiteOAuthCallback($sameSite))
            ->toBeInstanceOf(BadRequestHttpException::class);
    })->with([
        'default' => [null],
        'Lax' => ['Lax'],
    ]);
});
