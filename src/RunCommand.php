<?php

namespace ElChoco\FeedRelay;

use Flarum\Console\AbstractCommand;
use Symfony\Component\Console\Input\InputOption;

class RunCommand extends AbstractCommand
{
    public function __construct(private readonly Processor $processor, private readonly SourceService $sources) { parent::__construct(); }
    protected function configure(): void
    {
        $this->setName('feed-relay:run')->setDescription('Refresh one Feed Relay source, generate its RSS snapshot and optionally publish discussions.')
            ->addOption('source', null, InputOption::VALUE_REQUIRED, 'Fetch a specific enabled source now.');
    }
    protected function fire(): int
    {
        $this->sources->settings->set('el-choco-feed-relay.runner_at', gmdate('Y-m-d H:i:s'));
        try {
            $id = $this->input->getOption('source');
            if ($id !== null && (!ctype_digit((string) $id) || (int) $id < 1)) throw new RelayException('invalid_config');
            $count = $id ? $this->processor->run((int) $id) : $this->processor->due();
            $this->output->writeln('Feed Relay: '.($count === null ? 'no source due' : 'source refreshed; '.$count.' discussion(s) published').'.');
            return 0;
        } catch (RelayException $e) { $this->output->writeln('<error>Feed Relay: '.$e->reason.'</error>'); return 1; }
    }
}
