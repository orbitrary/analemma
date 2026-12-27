<?php

declare(strict_types=1);

namespace Orbitrary\Analemma\Command;

use Orbitrary\Analemma\Web\PngRenderer;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

#[AsCommand(name: 'analemma:setup', description: 'Retry automatic renderer setup and test PNG generation.')]
final readonly class SetupCommand
{
    public function __construct(private PngRenderer $renderer, private TranslatorInterface $translator)
    {
    }

    public function __invoke(OutputInterface $output): int
    {
        $status = $this->renderer->status(true);
        foreach ($status['reasons'] as $reason) {
            $output->writeln($this->translator->trans('admin.diagnostic.' . $reason));
        }
        $output->writeln($this->translator->trans('admin.renderer_' . $status['engine']));

        return $status['engine'] === 'unavailable' ? Command::FAILURE : Command::SUCCESS;
    }
}
