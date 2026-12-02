<?php

use App\Modules\Slots;
use App\Modules\Slots\EntryBeforeSave;
use CodeIgniter\Shield\Auth;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Services;
use PagingSystem\Libraries\Pages;
use PagingSystem\Module;

/**
 * The rule of the page module for every save of a page or a part. A person without the ability to use unfiltered HTML gets
 * the code taken out, and each refusal has a control that proves the same save goes through for someone who has it.
 *
 * @internal
 */
final class PageSaveFilterTest extends CIUnitTestCase
{
    private const PAGE  = 8;
    private const OTHER = 2;

    private const DIRTY = '<p>hi</p><script>alert(1)</script>';

    protected function setUp(): void
    {
        parent::setUp();
        service('autoloader')->addNamespace('PagingSystem', ROOTPATH . 'modules/PagingSystem');
    }

    protected function tearDown(): void
    {
        Services::resetSingle('modules');
        Services::resetSingle('auth');
        Services::resetSingle('permissions');
        parent::tearDown();
    }

    /**
     * Fill the slot as the module does, with a person who is signed in or not and may or may not use unfiltered HTML.
     *
     * @param array<string, mixed> $fields
     */
    private function save(int $model, array $fields, bool $signedIn, bool $may): EntryBeforeSave
    {
        Services::injectMock('modules', new class() {
            public function modelOf(string $module, string $key): ?int
            {
                return $key === 'page' ? 8 : null;
            }
        });
        Services::injectMock('auth', new class($signedIn) extends Auth {
            public function __construct(private bool $in)
            {
            }

            public function setAuthenticator(?string $alias = null): Auth
            {
                return $this;
            }

            public function loggedIn(): bool
            {
                return $this->in;
            }

            public function user(): ?User
            {
                return $this->in ? new User() : null;
            }
        });
        Services::injectMock('permissions', new class($may) {
            public function __construct(private bool $may)
            {
            }

            public function can(?object $user, string $ability): bool
            {
                return $ability === 'html.unfiltered' && $this->may;
            }
        });

        $slots = new Slots();
        (new Module())->slots($slots);

        return $slots->fill(Slots::ENTRY_BEFORE_SAVE, new EntryBeforeSave($model, $fields));
    }

    public function testAPersonWithoutTheAbilityGetsTheCodeTakenOut(): void
    {
        $fields = [Pages::HTML => self::DIRTY, Pages::CSS => '.a{}</style><script>1</script>', Pages::PROJECT => '{"pages":[]}'];
        $save   = $this->save(self::PAGE, $fields, true, false);

        $this->assertSame('<p>hi</p>', $save->get(Pages::HTML));
        $this->assertStringNotContainsString('<', (string) $save->get(Pages::CSS));
        $this->assertSame('', $save->get(Pages::PROJECT), 'Project data that no longer matches the code is cleared.');
    }

    public function testThePersonWithTheAbilityIsTheControl(): void
    {
        $fields = [Pages::HTML => self::DIRTY, Pages::CSS => '.a{}</style><script>1</script>', Pages::PROJECT => '{"pages":[]}'];

        $this->assertSame([], $this->save(self::PAGE, $fields, true, true)->changes());
    }

    public function testASaveWithNoSignedInPersonIsTrusted(): void
    {
        $this->assertSame([], $this->save(self::PAGE, [Pages::HTML => self::DIRTY], false, false)->changes());
    }

    public function testAnotherModelIsLeftAlone(): void
    {
        $this->assertSame([], $this->save(self::OTHER, [Pages::HTML => self::DIRTY], true, false)->changes());
    }

    public function testProjectDataFromAPersonWithoutTheAbilityIsAlwaysCleared(): void
    {
        $save = $this->save(self::PAGE, [Pages::HTML => '<p>hi</p>', Pages::CSS => '.a{color:red}', Pages::PROJECT => '{"pages":[{"component":"<script>1</script>"}]}'], true, false);

        $this->assertSame(['hyper_page_project_data' => ''], $save->changes(), 'Clean code, so only the project data changes.');
    }
}
