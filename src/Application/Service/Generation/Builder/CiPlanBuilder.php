<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Service\Generation\Builder;

use Semitexa\Dev\Application\Service\Generation\Data\FileType;
use Semitexa\Dev\Application\Service\Generation\Data\GenerationPlan;
use Semitexa\Dev\Application\Service\Generation\Data\PlannedFile;
use Semitexa\Dev\Application\Service\Generation\Support\TemplateRenderer;
use Semitexa\Dev\Application\Service\Generation\Support\TemplateResolver;

/**
 * make:ci — the pipeline file of the one CI host a project names.
 *
 * A project assumes no git host (dec-projects-are-host-neutral): its gates are
 * `bin/semitexa install` and `bin/semitexa test:run`, which any CI can run. This
 * writes them down in the format of the host the user asks for, and only then.
 */
final class CiPlanBuilder
{
    /** Host => where its pipeline lives and the template that writes it. */
    public const HOSTS = [
        'github' => ['path' => '.github/workflows/semitexa.yml', 'template' => 'ci-github.yml.tpl'],
        'gitlab' => ['path' => '.gitlab-ci.yml', 'template' => 'ci-gitlab.yml.tpl'],
    ];

    public function __construct(
        private readonly TemplateResolver $templateResolver,
        private readonly TemplateRenderer $renderer,
    ) {}

    /** @param array{host: string, dryRun?: bool} $params */
    public function build(array $params): GenerationPlan
    {
        $host = self::HOSTS[$params['host']] ?? throw new \InvalidArgumentException(sprintf(
            'No CI host %s: one of %s.',
            json_encode($params['host']),
            implode(', ', array_keys(self::HOSTS)),
        ));

        return new GenerationPlan(
            command: 'make:ci',
            files: [new PlannedFile(
                $host['path'],
                $this->renderer->render($this->templateResolver->resolve($host['template']), []),
                FileType::YamlFile,
            )],
            dryRun: $params['dryRun'] ?? false,
        );
    }
}
