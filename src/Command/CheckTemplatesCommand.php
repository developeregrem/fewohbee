<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\Template;
use App\Service\TemplatesService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Lists stored templates that use tags, filters, functions, tests or method calls the template
 * sandbox rejects, so operators can fix them before invoices or emails fail to render. It makes
 * the same check as saving a template. Other access to data is only checked while rendering, so
 * the output points to the preview instead of promising that every template renders.
 */
#[AsCommand(
    name: 'app:templates:check',
    description: 'List templates that use features not allowed in the template sandbox.',
)]
final class CheckTemplatesCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly TemplatesService $templatesService,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $io->note('Templates are checked without data. Whether every value they read is available only shows when they are rendered: open the preview of your own templates once.');
        $rows = [];

        foreach ($this->em->getRepository(Template::class)->findBy([], ['id' => 'ASC']) as $template) {
            $violation = $this->templatesService->findSandboxViolation($template);
            if (null !== $violation) {
                $rows[] = [
                    $template->getId(),
                    $template->getTemplateType()?->getName() ?? '',
                    $template->getName(),
                    $template->getLocale() ?? '',
                    $violation,
                ];
            }
        }

        if ([] === $rows) {
            $io->success('No template uses a tag, filter, function or method call the template sandbox rejects.');

            return Command::SUCCESS;
        }

        $io->table(['ID', 'Type', 'Name', 'Language', 'Problem'], $rows);
        $io->error(\sprintf('%d template(s) will not render until they are adjusted.', \count($rows)));

        return Command::FAILURE;
    }
}
