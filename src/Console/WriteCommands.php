<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Console;

use Closure;
use Nette\CommandLine\Command;
use Nette\CommandLine\Console;
use Nette\CommandLine\Normalizers;
use Nette\CommandLine\ParseResult;
use Nette\CommandLine\Prompt;
use Nette\CommandLine\UsageException;
use RuntimeException;
use Sunfox\ApcPdu\ApcPdu;
use Sunfox\ApcPdu\ApcPduClient;

/** @internal */
final readonly class WriteCommands
{
    /** @param Closure(ParseResult): ApcPduClient $client */
    public function __construct(
        private Console $out,
        private Prompt $prompt,
        private Closure $client,
    ) {
    }

    public function register(Command $program): void
    {
        $program->addSection('Write commands')->addText('  Confirm at the prompt or pass --yes.');
        $commands = [
            'on' => 'Turn on an outlet immediately',
            'off' => 'Turn off an outlet immediately',
            'reboot' => 'Interrupt power to an outlet and turn it back on',
            'set-name' => 'Set the outlet name',
            'set-link' => 'Set the external link for an outlet',
            'set-threshold' => 'Set an outlet alarm threshold in watts',
        ];
        foreach ($commands as $name => $description) {
            $command = $program->addCommand($name, $description, handler: $this->write(...));
            $command->addFlag('--yes', 'Confirm the change without prompting', '-y');
            $command->addArgument('number', 'Local outlet number', normalizer: Application::positive(...));
        }

        $program->getCommand('set-name')->addArgument('name', 'New outlet name');
        $program->getCommand('set-link')->addArgument('link', 'New external link');
        $threshold = $program->getCommand('set-threshold');
        $alarms = ['low', 'near-overload', 'overload'];
        $threshold->addArgument('alarm', implode(', ', $alarms), enum: $alarms);
        $threshold->addArgument(
            'watts',
            'Nonnegative whole watts',
            normalizer: static fn(mixed $value) => Normalizers::int($value, min: 0),
        );

        $reset = $program->addCommand('reset', 'Reset device or outlet counters', handler: $this->write(...));
        $reset->addArgument('scope', 'device or outlets (every outlet on this PDU)', enum: ['device', 'outlets']);
        $reset->addArgument('counter', 'energy or peak-power', enum: ['energy', 'peak-power']);
        $reset->addFlag('--yes', 'Confirm the reset without prompting', '-y');
    }

    private function write(ParseResult $args): void
    {
        $command = $args->command->name;
        $row = $args->get('--pdu');
        $operation = match ($command) {
            'reset' => 'reset ' . $args->get('counter'),
            'set-threshold' => 'set ' . $args->get('alarm') . ' threshold to ' . $args->get('watts') . ' W',
            default => $command,
        };
        $target = "PDU $row";
        if ($command !== 'reset') {
            $target .= ', outlet ' . $args->get('number');
        } elseif ($args->get('scope') === 'outlets') {
            $target .= ', all outlets';
        }

        if (!$args->get('--yes') && !$this->prompt->isInteractive()) {
            throw new UsageException("Pass `--yes` to confirm $operation on $target.", $args->command);
        }
        $client = ($this->client)($args);
        if (!$args->get('--yes')) {
            $host = Output::value($client->host);
            if ($this->prompt->choose("$host, $target, $operation?", ['y', 'n'], 'n') !== 'y') {
                throw new RuntimeException('Cancelled. No write sent.');
            }
        }

        $pdu = $client->pdu($row);
        if ($command === 'reset') {
            match ([$args->get('scope'), $args->get('counter')]) {
                ['device', 'energy'] => $pdu->resetEnergy(),
                ['device', 'peak-power'] => $pdu->resetPeakPower(),
                ['outlets', 'energy'] => $pdu->resetOutletsEnergy(),
                ['outlets', 'peak-power'] => $pdu->resetOutletsPeakPower(),
                default => throw new UsageException('Unknown reset target.', $args->command),
            };
        } else {
            $this->checkAddressing($client, $pdu);
            $outlet = $pdu->outlet($args->get('number'));
            match ($command) {
                'on' => $outlet->turnOn(),
                'off' => $outlet->turnOff(),
                'reboot' => $outlet->reboot(),
                'set-name' => $outlet->setName($args->get('name')),
                'set-link' => $outlet->setExternalLink($args->get('link')),
                'set-threshold' => match ($args->get('alarm')) {
                    'low' => $outlet->setLowLoadThreshold($args->get('watts')),
                    'near-overload' => $outlet->setNearOverloadThreshold($args->get('watts')),
                    'overload' => $outlet->setOverloadThreshold($args->get('watts')),
                    default => throw new UsageException('Unknown alarm.', $args->command),
                },
                default => throw new UsageException('Unknown outlet command.', $args->command),
            };
        }
        $this->out->writeLine("SET confirmed for $target ($operation).", 'green');
    }

    private function checkAddressing(ApcPduClient $client, ApcPdu $pdu): void
    {
        // A mixed NPS chain can shift the global outlet index even if the selected row looks valid.
        for ($row = 1; $row < $pdu->index; $row++) {
            $previous = $client->pdu($row)->getCapabilities();
            $selected = $pdu->getCapabilities();
            foreach (['outletCount', 'switchedOutletCount', 'meteredOutletCount'] as $field) {
                if ($previous->$field === null || $previous->$field !== $selected->$field) {
                    throw new RuntimeException("Cannot verify matching $field on PDU $row and PDU $pdu->index.");
                }
            }
        }
    }
}
