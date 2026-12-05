<?php

namespace Ibertrand\BankSync\Console\Command;

use Ibertrand\BankSync\Helper\Config;
use Ibertrand\BankSync\Service\ReviewFlagger;
use Magento\Framework\Console\Cli;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Flags bookings that may have gone to the wrong document for review in the booked transactions grid.
 * See ReviewFlagger for what counts as a suspect.
 */
class FlagSuspects extends Command
{
    public function __construct(
        protected readonly ReviewFlagger $reviewFlagger,
        protected readonly Config $config,
        ?string $name = null,
    ) {
        parent::__construct($name);
    }

    protected function configure()
    {
        $this
            ->setName('banksync:review:flag-suspects')
            ->setDescription(
                'Flag bookings below a confidence that were booked in a burst ("Book all green lines") for review',
            )
            ->addOption('from', null, InputOption::VALUE_REQUIRED, 'Booked from (inclusive), e.g. 2026-03-14')
            ->addOption('to', null, InputOption::VALUE_REQUIRED, 'Booked before (exclusive); default: now')
            ->addOption(
                'below',
                null,
                InputOption::VALUE_REQUIRED,
                'Only bookings with a confidence below this; default: the acceptance threshold',
            )
            ->addOption(
                'burst-size',
                null,
                InputOption::VALUE_REQUIRED,
                'Minimum bookings within the burst window, this one included; 1 for all bookings',
                '3',
            )
            ->addOption('burst-minutes', null, InputOption::VALUE_REQUIRED, 'Burst window either side, in minutes', '2')
            ->addOption('all', null, InputOption::VALUE_NONE, 'Also flag suspects whose amount and number match')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only list what would be flagged');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        // Dates are normalised before they reach SQL: MySQL does not read "14.03.2026" or "yesterday"
        // as the date PHP does, and would silently compare them as text.
        $from = $this->toSqlDate((string) $input->getOption('from'));
        if ($from === null) {
            $output->writeln('<error>--from is required: the first booking time to check, e.g. 2026-03-14</error>');
            return Cli::RETURN_FAILURE;
        }
        $to = null;
        if ((string) $input->getOption('to') !== '') {
            $to = $this->toSqlDate((string) $input->getOption('to'));
            if ($to === null) {
                $output->writeln('<error>--to is not a date</error>');
                return Cli::RETURN_FAILURE;
            }
        }
        // No end: created_at is set by the database, so "now" from PHP could cut off the latest bookings.
        $until = $to ?? 'now';
        $to ??= '9999-12-31 23:59:59';
        $below = $input->getOption('below') !== null
            ? (float) $input->getOption('below')
            : $this->config->getAcceptConfidenceThreshold();

        $suspects = $this->reviewFlagger->findSuspects(
            $from,
            $to,
            $below,
            max(1, (int) $input->getOption('burst-size')),
            max(0, (int) $input->getOption('burst-minutes')),
        );

        $notes = [];
        $table = new Table($output);
        $table->setHeaders(['ID', 'Booked', 'Payer', 'Amount', 'Document', 'Review note']);
        foreach ($suspects as $row) {
            $note = $this->reviewFlagger->getReviewNote($row, (bool) $input->getOption('all'));
            if ($note === null) {
                continue;
            }
            $notes[(int) $row['entity_id']] = $note;
            $table->addRow([
                $row['entity_id'],
                $row['created_at'],
                mb_strimwidth((string) $row['payer_name'], 0, 30, '…'),
                $row['amount'],
                $row['document_nr'],
                $note,
            ]);
        }

        $output->writeln(sprintf(
            '%d unflagged booking(s) below %s booked in bursts from %s until %s; %d need review, %d match on amount and number.',
            count($suspects),
            $below,
            $from,
            $until,
            count($notes),
            count($suspects) - count($notes),
        ));
        if ($notes === []) {
            return Cli::RETURN_SUCCESS;
        }
        $table->render();

        if ($input->getOption('dry-run')) {
            $output->writeln('Dry run: nothing flagged.');
            return Cli::RETURN_SUCCESS;
        }
        $flagged = $this->reviewFlagger->flag($notes);
        $output->writeln(sprintf(
            '%d booking(s) flagged. Filter the booked transactions grid on Review: "Needs review".',
            $flagged,
        ));
        return Cli::RETURN_SUCCESS;
    }

    /**
     * A date as MySQL reads it ("Y-m-d H:i:s", UTC like created_at), or null if PHP can't read it.
     *
     * @param string $date
     * @return string|null
     */
    public function toSqlDate(string $date): ?string
    {
        $timestamp = $date === '' ? false : strtotime($date);
        return $timestamp === false ? null : gmdate('Y-m-d H:i:s', $timestamp);
    }
}
