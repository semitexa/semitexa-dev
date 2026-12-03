<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Unit\Ai\Verify\Structure;

use PHPUnit\Framework\TestCase;
use Semitexa\Dev\Application\Service\Ai\Verify\ChangedFile;
use Semitexa\Dev\Application\Service\Ai\Verify\Structure\ClassDeclaration;
use Semitexa\Dev\Application\Service\Ai\Verify\Structure\DeclarationPlacement;
use Semitexa\Dev\Application\Service\Ai\Verify\Structure\DetectedModule;
use Semitexa\Dev\Application\Service\Ai\Verify\Structure\ModuleStructureSpecLoader;
use Semitexa\Dev\Application\Service\Ai\Verify\Structure\ModuleStructureValidator;
use Semitexa\Dev\Application\Service\Ai\Verify\Structure\ModuleStructureViolation;
use Semitexa\Dev\Application\Service\Ai\Verify\VerificationExecutor;
use Semitexa\Dev\Application\Service\Ai\Verify\VerificationPlan;
use Semitexa\Dev\Application\Service\Ai\Verify\VerificationPlanner;
use Semitexa\Dev\Application\Service\Ai\Verify\VerificationResult;
use Semitexa\Dev\Application\Service\Ai\Verify\VerificationTarget;
use Symfony\Component\Console\Application;

/**
 * d-20261203-application-ui-layout: a form (#[AsFormSubmitAction]) lives
 * under Application/Ui/Form/. A form that already exists elsewhere is a
 * warning for one release; a form file the verified change ADDS elsewhere
 * fails ai:verify and is told its target path.
 */
final class FormPlacementTest extends TestCase
{
    private const FORM = <<<'PHP'
        <?php

        namespace App\Modules\Hello\Application\Service\Submit;

        use Semitexa\Core\Attribute\AsService;
        use Semitexa\PlatformUi\Attribute\AsFormSubmitAction;

        #[AsService]
        #[AsFormSubmitAction(self::NAME)]
        final class FeedbackFormAction
        {
            public const NAME = 'hello.feedback';
        }
        PHP;

    private const IN_SERVICE = 'src/modules/Hello/src/Application/Service/Submit/FeedbackFormAction.php';

    private string $root;

    private string $projectRoot;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/semitexa-form-placement-' . uniqid();
        mkdir($this->root, 0755, true);
        $this->projectRoot = dirname(__DIR__, 7);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function test_an_existing_form_under_service_is_a_warning_naming_its_home(): void
    {
        $this->write(self::IN_SERVICE, self::FORM);

        $violations = $this->validate();

        $this->assertCount(1, $violations);
        $this->assertSame(ModuleStructureViolation::CODE_FORM_WRONG_LOCATION, $violations[0]->code);
        $this->assertSame(ModuleStructureViolation::SEVERITY_WARNING, $violations[0]->severity);
        $this->assertSame(self::IN_SERVICE, $violations[0]->path);
        // A form with no Form suffix keeps its Action name: no rename is asked for.
        $this->assertSame('src/modules/Hello/src/Application/Ui/Form/<Feature>/FeedbackFormAction.php', $violations[0]->expected);
        $this->assertStringContainsString('#[AsFormSubmitAction]', $violations[0]->suggestedFix);
        $this->assertStringContainsString('d-20261203-application-ui-layout', $violations[0]->rationale());
    }

    public function test_a_form_the_change_adds_under_service_is_an_error(): void
    {
        $this->write(self::IN_SERVICE, self::FORM);

        $violations = $this->validate([self::IN_SERVICE]);

        $this->assertCount(1, $violations);
        $this->assertSame(ModuleStructureViolation::SEVERITY_ERROR, $violations[0]->severity);
        $this->assertStringContainsString('Application/Ui/Form/<Feature>/FeedbackFormAction.php', $violations[0]->message);
    }

    public function test_a_class_named_neither_form_nor_action_is_given_the_form_suffix(): void
    {
        $path = 'src/modules/Hello/src/Application/Service/Contact.php';
        $this->write($path, str_replace('FeedbackFormAction', 'Contact', self::FORM));

        $violations = $this->validate();

        $this->assertCount(1, $violations);
        $this->assertSame('src/modules/Hello/src/Application/Ui/Form/<Feature>/ContactForm.php', $violations[0]->expected);
    }

    public function test_a_form_under_ui_form_passes_with_or_without_a_feature_and_the_tree_is_allowed(): void
    {
        $flat = 'src/modules/Hello/src/Application/Ui/Form/FeedbackForm.php';
        $grouped = 'src/modules/Hello/src/Application/Ui/Form/Contact/ContactForm.php';
        $this->write($flat, self::FORM);
        $this->write($grouped, self::FORM);

        $this->assertSame([], $this->validate([$flat, $grouped]));

        // The allowlist walk knows Application/Ui/Form too.
        $spec = (new ModuleStructureSpecLoader($this->projectRoot))->load();
        $walk = (new ModuleStructureValidator($this->root, $spec))->validate(
            new DetectedModule(name: 'Hello', relativePath: 'src/modules/Hello', kind: DetectedModule::KIND_APPLICATION),
        );
        $this->assertSame([], array_map(static fn (ModuleStructureViolation $v): string => $v->code . ' ' . $v->path, $walk));
    }

    public function test_only_the_attribute_makes_a_form(): void
    {
        $this->assertTrue(ClassDeclaration::declares("<?php\n#[AsService, \\Semitexa\\PlatformUi\\Attribute\\AsFormSubmitAction('a')]\nfinal class A {}\n", 'AsFormSubmitAction'));
        $this->assertTrue(ClassDeclaration::declares("<?php\nuse Semitexa\\PlatformUi\\Attribute\\AsFormSubmitAction as Form;\n#[Form('a')]\nfinal class A {}\n", 'AsFormSubmitAction'));
        // Class names are case-insensitive, aliases and qualified names included (review dev#348).
        $this->assertTrue(ClassDeclaration::declares("<?php\nuse Semitexa\\PlatformUi\\Attribute\\AsFormSubmitAction as Form;\n#[form('a')]\nfinal class A {}\n", 'AsFormSubmitAction'));
        $this->assertTrue(ClassDeclaration::declares("<?php\nuse Semitexa\\PlatformUi\\Attribute\\asformsubmitaction as Form;\n#[Form('a')]\nfinal class A {}\n", 'AsFormSubmitAction'));
        $this->assertTrue(ClassDeclaration::declares("<?php\n#[\\Semitexa\\PlatformUi\\Attribute\\ASFORMSUBMITACTION('a')]\nfinal class A {}\n", 'AsFormSubmitAction'));
        // The registry that reads the attribute, and a class that implements the form contracts without it, are no forms.
        $this->assertFalse(ClassDeclaration::declares("<?php\nuse Semitexa\\PlatformUi\\Attribute\\AsFormSubmitAction;\nfinal class Discovery { public function of(): string { return AsFormSubmitAction::class; } }\n", 'AsFormSubmitAction'));
        $this->assertFalse(ClassDeclaration::declares("<?php\nfinal class A implements UiFormSubmitActionInterface {}\n", 'AsFormSubmitAction'));
    }

    public function test_an_unreadable_file_is_reported_once_by_verify(): void
    {
        $path = 'src/modules/Hello/src/Application/Service/Gone.php';
        mkdir(dirname($this->root . '/' . $path), 0755, true);
        symlink($this->root . '/nowhere.php', $this->root . '/' . $path);

        $result = $this->verify([new ChangedFile('src/modules/Hello/src/Application/Service/Other.php', ChangedFile::KIND_SERVICE, ChangedFile::STATUS_MODIFIED)]);

        $this->assertSame(VerificationResult::STATUS_FAIL, $result->status, $result->signal);
        $this->assertCount(1, $result->diagnostics, json_encode($result->diagnostics) ?: '');
        $this->assertSame($path, $result->diagnostics[0]['path']);
    }

    public function test_verify_warns_on_an_existing_form_and_fails_on_a_new_one(): void
    {
        $this->write(self::IN_SERVICE, self::FORM);

        $existing = $this->verify([new ChangedFile(self::IN_SERVICE, ChangedFile::KIND_SERVICE, ChangedFile::STATUS_MODIFIED)]);
        $this->assertSame(VerificationResult::STATUS_PASS, $existing->status, $existing->signal);
        $this->assertCount(1, $existing->warnings);
        $this->assertStringContainsString(ModuleStructureViolation::CODE_FORM_WRONG_LOCATION, $existing->signal);

        $new = $this->verify([new ChangedFile(self::IN_SERVICE, ChangedFile::KIND_SERVICE, ChangedFile::STATUS_ADDED)]);
        $this->assertSame(VerificationResult::STATUS_FAIL, $new->status, $new->signal);
        $this->assertCount(1, $new->diagnostics);
        $this->assertSame(ModuleStructureViolation::CODE_FORM_WRONG_LOCATION, $new->diagnostics[0]['code']);
    }

    /**
     * @param list<string> $added
     *
     * @return list<ModuleStructureViolation>
     */
    private function validate(array $added = []): array
    {
        return DeclarationPlacement::form($this->root)->violations(
            new DetectedModule(name: 'Hello', relativePath: 'src/modules/Hello', kind: DetectedModule::KIND_APPLICATION),
            $added,
        );
    }

    /** @param list<ChangedFile> $changed */
    private function verify(array $changed): VerificationResult
    {
        $plan = (new VerificationPlanner($this->root))->plan($changed, VerificationPlan::SCOPE_MINIMAL);
        $targets = array_values(array_filter(
            $plan->targets,
            static fn (VerificationTarget $t): bool => $t->type === VerificationTarget::TYPE_MODULE_STRUCTURE,
        ));
        $this->assertCount(1, $targets);

        $executor = new VerificationExecutor(
            new Application(),
            $this->root,
            specLoader: new ModuleStructureSpecLoader($this->projectRoot),
        );

        return $executor->execute(new VerificationPlan(
            scope: VerificationPlan::SCOPE_MINIMAL,
            effectiveScope: VerificationPlan::SCOPE_MINIMAL,
            changedFiles: $changed,
            targets: $targets,
        ))[0];
    }

    private function write(string $relativePath, string $contents): void
    {
        $path = $this->root . '/' . $relativePath;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0755, true);
        }
        file_put_contents($path, $contents);
    }
}
