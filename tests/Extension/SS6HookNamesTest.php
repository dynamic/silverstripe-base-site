<?php

namespace Dynamic\Base\Test\Extension;

use ReflectionClass;
use SilverStripe\Core\ClassInfo;
use SilverStripe\Core\Extension;
use SilverStripe\Dev\SapphireTest;

/**
 * Class SS6HookNamesTest.
 *
 * Silverstripe 6.0.0 renamed 22 extension hooks. An Extension that declares an old name
 * still loads, but the hook is never called, so nothing else reports the mistake.
 */
class SS6HookNamesTest extends SapphireTest
{
    protected $usesDatabase = false;

    /**
     * Old hook name => new hook name, from "Changes to some extension hook names" in the
     * Silverstripe CMS 6.0.0 changelog.
     */
    private const RENAMED_HOOKS = [
        'afterMemberLoggedIn' => 'onAfterMemberLoggedIn',
        'afterMemberLoggedOut' => 'onAfterMemberLoggedOut',
        'authenticationFailed' => 'onAuthenticationFailed',
        'authenticationFailedUnknownUser' => 'onAuthenticationFailedUnknownUser',
        'authenticationSucceeded' => 'onAuthenticationSucceeded',
        'beforeMemberLoggedIn' => 'onBeforeMemberLoggedIn',
        'beforeMemberLoggedOut' => 'onBeforeMemberLoggedOut',
        'init' => 'onInit',
        'flushCache' => 'onFlushCache',
        'forgotPassword' => 'onForgotPassword',
        'getDefaultRecords' => 'updateDefaultRecords',
        'MetaComponents' => 'updateMetaComponents',
        'MetaTags' => 'updateMetaTags',
        'populateDefaults' => 'onAfterPopulateDefaults',
        'registerFailedLogin' => 'onRegisterFailedLogin',
        'requireDefaultRecords' => 'onRequireDefaultRecords',
        'validate' => 'updateValidate',
        'updateLinkPageAdd' => 'updateLinkRecordAdd',
        'updateSiteTreeAsUL' => 'updateTreeAsUL',
        'updateSiteTreeHints' => 'updateTreeHints',
        'updateCurrentPageID' => 'updateCurrentRecordID',
        'onAfterRenewToken' => 'onAfterRenewSession',
    ];

    /**
     * No Extension this module ships may declare a hook name that Silverstripe 6 never calls.
     */
    public function testNoExtensionDeclaresARenamedHook(): void
    {
        $extensions = array_filter(
            ClassInfo::subclassesFor(Extension::class, false),
            static fn (string $class): bool => str_starts_with($class, 'Dynamic\\Base\\')
                && !str_starts_with($class, 'Dynamic\\Base\\Test\\')
        );

        $this->assertNotEmpty($extensions, 'Found no Dynamic\\Base extensions to scan, so this test checks nothing.');

        $dead = [];
        foreach ($extensions as $class) {
            $reflection = new ReflectionClass($class);
            foreach (self::RENAMED_HOOKS as $old => $new) {
                if ($reflection->hasMethod($old)) {
                    $dead[] = sprintf('%s::%s() must be renamed to %s()', $class, $old, $new);
                }
            }
        }

        $this->assertSame([], $dead, "Silverstripe 6 never calls these hooks:\n" . implode("\n", $dead));
    }
}
