<?php declare(strict_types=1);

namespace Voltimax\Chat\Tests\Unit\Subscriber;

use PHPUnit\Framework\TestCase;
use Shopware\Core\PlatformRequest;
use Shopware\Storefront\Framework\Routing\StorefrontRouteScope;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Voltimax\Chat\Subscriber\AffiliateGuardSubscriber;

/**
 * GrootBot's affiliateCode must never overwrite a third-party affiliate or
 * campaign code already stored in the shop session (e.g. from a Google Ads
 * or partner link). Shopware's AffiliateTrackingListener (priority -21)
 * writes any query code into the session unconditionally — this guard runs
 * at -20 and strips the GrootBot param first when the session is claimed.
 */
class AffiliateGuardSubscriberTest extends TestCase
{
    private AffiliateGuardSubscriber $subscriber;

    protected function setUp(): void
    {
        $this->subscriber = new AffiliateGuardSubscriber();
    }

    private function makeEvent(array $query, array $sessionValues = [], bool $storefront = true, bool $withSession = true): ControllerEvent
    {
        $request = new Request($query);
        if ($storefront) {
            $request->attributes->set(PlatformRequest::ATTRIBUTE_ROUTE_SCOPE, [StorefrontRouteScope::ID]);
        }
        if ($withSession) {
            $session = new Session(new MockArraySessionStorage());
            foreach ($sessionValues as $k => $v) {
                $session->set($k, $v);
            }
            $request->setSession($session);
        }

        $kernel = $this->createMock(HttpKernelInterface::class);

        return new ControllerEvent($kernel, static fn () => null, $request, HttpKernelInterface::MAIN_REQUEST);
    }

    public function testRunsBeforeShopwareAffiliateListener(): void
    {
        $events = AffiliateGuardSubscriber::getSubscribedEvents();
        $this->assertArrayHasKey(KernelEvents::CONTROLLER, $events);
        // Shopware's AffiliateTrackingListener runs at -21 — the guard must run earlier.
        $this->assertGreaterThan(-21, $events[KernelEvents::CONTROLLER][0][1]);
    }

    public function testGrootCodeIsStrippedWhenPartnerCodeInSession(): void
    {
        $event = $this->makeEvent(
            ['affiliateCode' => 'GrootBot'],
            ['affiliateCode' => 'SomePartner'],
        );
        $this->subscriber->guardAffiliateCode($event);
        $this->assertFalse($event->getRequest()->query->has('affiliateCode'));
        // Session value untouched — the partner keeps the attribution.
        $this->assertSame('SomePartner', $event->getRequest()->getSession()->get('affiliateCode'));
    }

    public function testGrootCodePassesOnUnclaimedSession(): void
    {
        $event = $this->makeEvent(['affiliateCode' => 'GrootBot']);
        $this->subscriber->guardAffiliateCode($event);
        // No prior code — Shopware's listener may attribute to GrootBot.
        $this->assertSame('GrootBot', $event->getRequest()->query->get('affiliateCode'));
    }

    public function testGrootCodePassesWhenSessionAlreadyGroot(): void
    {
        $event = $this->makeEvent(
            ['affiliateCode' => 'GrootBot'],
            ['affiliateCode' => 'GrootBot'],
        );
        $this->subscriber->guardAffiliateCode($event);
        $this->assertSame('GrootBot', $event->getRequest()->query->get('affiliateCode'));
    }

    public function testThirdPartyCodeIsNeverTouched(): void
    {
        // A partner click AFTER GrootBot must keep Shopware's native
        // last-touch behavior — only GrootBot is demoted, nobody else.
        $event = $this->makeEvent(
            ['affiliateCode' => 'SomePartner', 'campaignCode' => 'summer-sale'],
            ['affiliateCode' => 'GrootBot'],
        );
        $this->subscriber->guardAffiliateCode($event);
        $this->assertSame('SomePartner', $event->getRequest()->query->get('affiliateCode'));
        $this->assertSame('summer-sale', $event->getRequest()->query->get('campaignCode'));
    }

    public function testCampaignCodeGuardedSymmetrically(): void
    {
        $event = $this->makeEvent(
            ['campaignCode' => 'GrootBot'],
            ['campaignCode' => 'adwords-q4'],
        );
        $this->subscriber->guardAffiliateCode($event);
        $this->assertFalse($event->getRequest()->query->has('campaignCode'));
    }

    public function testEmptySessionCodeDoesNotBlockGroot(): void
    {
        $event = $this->makeEvent(
            ['affiliateCode' => 'GrootBot'],
            ['affiliateCode' => ''],
        );
        $this->subscriber->guardAffiliateCode($event);
        $this->assertSame('GrootBot', $event->getRequest()->query->get('affiliateCode'));
    }

    public function testNonStorefrontRouteIgnored(): void
    {
        $event = $this->makeEvent(
            ['affiliateCode' => 'GrootBot'],
            ['affiliateCode' => 'SomePartner'],
            storefront: false,
        );
        $this->subscriber->guardAffiliateCode($event);
        $this->assertSame('GrootBot', $event->getRequest()->query->get('affiliateCode'));
    }

    public function testRequestWithoutSessionIgnored(): void
    {
        $event = $this->makeEvent(['affiliateCode' => 'GrootBot'], withSession: false);
        $this->subscriber->guardAffiliateCode($event);
        $this->assertSame('GrootBot', $event->getRequest()->query->get('affiliateCode'));
    }
}
