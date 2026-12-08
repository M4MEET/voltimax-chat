<?php declare(strict_types=1);

namespace Voltimax\Chat\Subscriber;

use Shopware\Core\Checkout\Order\SalesChannel\OrderService;
use Shopware\Core\PlatformRequest;
use Shopware\Storefront\Framework\Routing\StorefrontRouteScope;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Makes "GrootBot" a NON-OVERRIDING affiliate/campaign code.
 *
 * Shopware's AffiliateTrackingListener (KernelEvents::CONTROLLER, priority
 * -21) unconditionally writes any affiliateCode/campaignCode query param into
 * the session, and the session value lands on the placed order. Groot chat
 * product links always carry affiliateCode=GrootBot, so without this guard a
 * customer who arrived through a paid or partner link
 * (?affiliateCode=SomePartner) and then clicked a chat recommendation would
 * have the partner's attribution silently overwritten by GrootBot.
 *
 * This subscriber runs just BEFORE Shopware's listener (priority -20) and
 * removes the GrootBot code from the request when the session already holds a
 * different, non-empty code — GrootBot only claims sessions nobody else has
 * claimed. Third-party codes are never touched and keep Shopware's native
 * last-touch behavior (a partner click after GrootBot still wins).
 */
class AffiliateGuardSubscriber implements EventSubscriberInterface
{
    public const GROOT_CODE = 'GrootBot';

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::CONTROLLER => [
                ['guardAffiliateCode', -20],
            ],
        ];
    }

    public function guardAffiliateCode(ControllerEvent $event): void
    {
        $request = $event->getRequest();

        /** @var list<string> $scopes */
        $scopes = $request->attributes->get(PlatformRequest::ATTRIBUTE_ROUTE_SCOPE, []);
        if (!\in_array(StorefrontRouteScope::ID, $scopes, true)) {
            return;
        }

        if (!$request->hasSession()) {
            return;
        }
        $session = $request->getSession();

        $keys = [OrderService::AFFILIATE_CODE_KEY, OrderService::CAMPAIGN_CODE_KEY];
        foreach ($keys as $key) {
            if ($request->query->get($key) !== self::GROOT_CODE) {
                continue;
            }
            $existing = $session->get($key);
            if ($existing && $existing !== self::GROOT_CODE) {
                $request->query->remove($key);
            }
        }
    }
}
