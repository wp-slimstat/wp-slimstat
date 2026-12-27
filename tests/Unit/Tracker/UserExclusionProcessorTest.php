<?php

declare(strict_types=1);

namespace WpSlimstat\Tests\Unit\Tracker;

use Brain\Monkey\Functions;
use SlimStat\Tracker\Processor;
use WpSlimstat\Tests\Unit\WpSlimstatTestCase;

/**
 * Unit tests for Processor::isUserExcluded() covering ignore_wp_users,
 * ignore_users, and ignore_capabilities (both role slugs and capability keys).
 */
class UserExclusionProcessorTest extends WpSlimstatTestCase
{
    /** @var array<string, mixed> */
    private array $savedSettings = [];
    /** @var object|null */
    private $currentUser = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->savedSettings = \wp_slimstat::$settings;
        $this->currentUser   = null;

        Functions\stubs([
            'wp_get_current_user' => fn() => $this->currentUser,
            'sanitize_text_field' => static fn($str) => is_string($str) ? trim(strip_tags($str)) : '',
            'wp_unslash'          => static fn($v) => is_string($v) ? stripslashes($v) : $v,
        ]);
    }

    protected function tearDown(): void
    {
        \wp_slimstat::$settings = $this->savedSettings;
        parent::tearDown();
    }

    private function makeUser(int $id, string $login = '', array $roles = [], array $allcaps = []): object
    {
        $user             = new \stdClass();
        $user->ID         = $id;
        $user->roles      = $roles;
        $user->allcaps    = $allcaps;
        $user->data       = new \stdClass();
        $user->data->ID   = $id;
        $user->data->user_login = $login;
        $user->data->user_email = $login ? "{$login}@example.com" : '';
        return $user;
    }

    private function setSettings(array $overrides): void
    {
        \wp_slimstat::$settings = array_merge([
            'ignore_wp_users'     => 'off',
            'ignore_users'        => '',
            'ignore_capabilities' => '',
        ], $overrides);
    }

    public function testIgnoreWpUsersToggleAndAnonymousUsers(): void
    {
        $this->setSettings(['ignore_wp_users' => 'on']);
        $this->currentUser = $this->makeUser(1, 'admin', ['administrator']);
        $this->assertTrue(Processor::isUserExcluded());

        $this->setSettings(['ignore_wp_users' => 'off']);
        $this->assertFalse(Processor::isUserExcluded());

        $this->setSettings(['ignore_wp_users' => 'on']);
        $this->currentUser = $this->makeUser(0);
        $this->assertFalse(Processor::isUserExcluded());

        $this->currentUser = null;
        $this->assertFalse(Processor::isUserExcluded());
    }

    public function testIgnoreUsersBlacklist(): void
    {
        $this->setSettings(['ignore_users' => 'parhumm']);
        $this->currentUser = $this->makeUser(1, 'parhumm', ['administrator']);
        $this->assertTrue(Processor::isUserExcluded());

        $this->currentUser = $this->makeUser(2, 'editor_user', ['editor']);
        $this->assertFalse(Processor::isUserExcluded());

        $this->setSettings(['ignore_users' => 'alice, bob, charlie']);
        $this->currentUser = $this->makeUser(3, 'bob', ['subscriber']);
        $this->assertTrue(Processor::isUserExcluded());

        $this->setSettings(['ignore_users' => '']);
        $this->currentUser = $this->makeUser(1, 'admin', ['administrator']);
        $this->assertFalse(Processor::isUserExcluded());
    }

    public function testIgnoreCapabilitiesMatchesRolesAndGrantedCapabilityKeys(): void
    {
        $this->setSettings(['ignore_capabilities' => 'editor']);
        $this->currentUser = $this->makeUser(2, 'editor_user', ['editor']);
        $this->assertTrue(Processor::isUserExcluded());

        $this->currentUser = $this->makeUser(1, 'admin', ['administrator']);
        $this->assertFalse(Processor::isUserExcluded());

        $this->setSettings(['ignore_capabilities' => 'editor, subscriber']);
        $this->currentUser = $this->makeUser(4, 'sub_user', ['subscriber']);
        $this->assertTrue(Processor::isUserExcluded());

        $this->setSettings(['ignore_capabilities' => 'shop_manager']);
        $this->currentUser = $this->makeUser(5, 'multiuser', ['editor', 'shop_manager']);
        $this->assertTrue(Processor::isUserExcluded());

        $this->setSettings(['ignore_capabilities' => 'manage_options']);
        $this->currentUser = $this->makeUser(1, 'admin', ['administrator'], ['manage_options' => true, 'edit_posts' => true, 'read' => true]);
        $this->assertTrue(Processor::isUserExcluded());

        $this->currentUser = $this->makeUser(2, 'editor_user', ['editor'], ['edit_posts' => true, 'read' => true]);
        $this->assertFalse(Processor::isUserExcluded());

        $this->setSettings(['ignore_capabilities' => 'edit_posts']);
        $this->currentUser = $this->makeUser(3, 'contributor', ['contributor'], ['edit_posts' => true, 'read' => true]);
        $this->assertTrue(Processor::isUserExcluded());

        $this->setSettings(['ignore_capabilities' => 'manage_options']);
        $this->currentUser = $this->makeUser(4, 'limited', ['subscriber'], ['manage_options' => false, 'read' => true]);
        $this->assertFalse(Processor::isUserExcluded());
    }
}
