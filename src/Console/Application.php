<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Console;

use Composer\InstalledVersions;
use InvalidArgumentException;
use Nette\CommandLine\Attributes as Cli;
use Nette\CommandLine\Command;
use Nette\CommandLine\Console;
use Nette\CommandLine\Normalizers;
use Nette\CommandLine\ParseResult;
use Nette\CommandLine\Prompt;
use Nette\CommandLine\Runner;
use RuntimeException;
use Sunfox\ApcPdu\ApcPdu;
use Sunfox\ApcPdu\ApcPduClient;
use Sunfox\ApcPdu\DeviceMetric;
use Sunfox\ApcPdu\OutletMetric;
use Sunfox\ApcPdu\PduException;
use Sunfox\ApcPdu\WriteUnconfirmedException;

/** @internal */
final readonly class Application
{
    private Output $output;

    public function __construct(
        private Console $out = new Console(),
        private Console $err = new Console(STDERR),
        private ?ApcPduClient $client = null,
    ) {
        $this->output = new Output($out);
    }

    /** @param list<string>|null $argv */
    public function run(?array $argv = null): int
    {
        $program = new Command('apc-pdu', commandRequired: true);
        $program->addOption(
            '--pdu',
            'Network Port Sharing row (1-4)',
            valueName: 'N',
            normalizer: static fn(mixed $value) => Normalizers::int($value, min: 1, max: 4),
            default: 1,
        );
        $program->addFlag('--v1', 'Use SNMPv1 instead of SNMPv3');
        $program->addSection('Read-only commands')->addCommandsFrom($this);
        $writes = new WriteCommands($this->out, new Prompt($this->err), $this->client(...));
        $writes->register($program);
        foreach (['metrics' => DeviceMetric::cases(), 'outlet-metrics' => OutletMetric::cases()] as $name => $cases) {
            $names = implode(', ', array_column($cases, 'value'));
            $program->getCommand($name)->addSection('Available metrics')->addText('  ' . wordwrap($names, 76, "\n  "));
        }
        $program->addSection('Examples')->addText(<<<'HELP'
              apc-pdu status
              apc-pdu outlet 5 --pdu 2
              apc-pdu metrics power energy
              apc-pdu outlet-metrics 5 current state
              apc-pdu telemetry 2 6
              apc-pdu on 5 --pdu 2
            HELP);
        $program->addSection('Connection')->addText(<<<'HELP'
              Set PDU_HOST in your shell or in .env in the current directory.
              SNMPv3 uses PDU_SNMP_USER, PDU_SNMP_AUTH_PASS and optionally PDU_SNMP_PRIV_PASS.
              SNMPv1 uses PDU_SNMP_COMMUNITY (default public).
            HELP);

        $runner = new Runner(
            $program,
            title: static fn(Console $out) => $out->color('aqua', 'APC PDU'),
            version: InstalledVersions::getPrettyVersion('sunfoxcz/apc-pdu'),
            colorFlag: true,
            helpWhenEmpty: true,
            out: $this->out,
            err: $this->err,
        );

        try {
            return $runner->run($argv);
        } catch (WriteUnconfirmedException) {
            $this->err->writeLine(
                'Write unconfirmed. Check the state, counter or event log before retrying.',
                'red',
            );
        } catch (PduException $failure) {
            $this->err->writeLine('PDU operation failed (' . $failure::class . ').', 'red');
        } catch (InvalidArgumentException | RuntimeException $failure) {
            $this->err->writeLine($failure->getMessage(), 'red');
        }
        return 1;
    }

    #[Cli\Command('Show model, firmware and serial numbers')]
    public function identity(ParseResult $args): void
    {
        $this->output->details('Identity', $this->pdu($args)->getIdentity());
    }

    #[Cli\Command('Show total, metered and switched outlet counts')]
    public function capabilities(ParseResult $args): void
    {
        $this->output->details('Capabilities', $this->pdu($args)->getCapabilities());
    }

    #[Cli\Command('Show device measurements, load and alarm thresholds')]
    public function status(ParseResult $args): void
    {
        $this->output->details('Device status', $this->pdu($args)->getStatus());
    }

    #[Cli\Command('Show one outlet including its switch state and peak power')]
    public function outlet(
        ParseResult $args,
        #[Cli\Argument('Local outlet number', normalizer: [self::class, 'positive'])]
        int $number,
    ): void {
        $this->output->details("Outlet $number", $this->pdu($args)->outlet($number)->getStatus());
    }

    /** @param list<DeviceMetric> $metric */
    #[Cli\Command('Read selected device metrics')]
    public function metrics(
        ParseResult $args,
        #[Cli\Argument('Device metrics', enum: DeviceMetric::class, repeatable: true)]
        array $metric,
    ): void {
        $pdu = $this->pdu($args);
        $this->output->metrics("PDU $pdu->index", $metric, $pdu->getMetrics($metric));
    }

    /** @param list<OutletMetric> $metric */
    #[Cli\Command('Read selected metrics on one outlet')]
    public function outletMetrics(
        ParseResult $args,
        #[Cli\Argument('Local outlet number', normalizer: [self::class, 'positive'])]
        int $number,
        #[Cli\Argument('Outlet metrics', enum: OutletMetric::class, repeatable: true)]
        array $metric,
    ): void {
        $outlet = $this->pdu($args)->outlet($number);
        $this->output->metrics("PDU $outlet->pduIndex, outlet $number", $metric, $outlet->getMetrics($metric));
    }

    #[Cli\Command('List outlet names, types, links and alarm thresholds')]
    public function inventory(ParseResult $args): void
    {
        $this->output->inventory($this->pdu($args)->getInventory());
    }

    #[Cli\Command('Show device status and readings for all outlets')]
    public function snapshot(ParseResult $args): void
    {
        $snapshot = $this->pdu($args)->getSnapshot();
        $this->output->details('Device status', $snapshot->device);
        $this->output->outlets($snapshot->outlets);
    }

    /** @param list<int> $outlet */
    #[Cli\Command('Sample the device and selected outlets, or all outlets by default')]
    public function telemetry(
        ParseResult $args,
        #[Cli\Argument('Local outlet numbers', normalizer: [self::class, 'positive'], repeatable: true)]
        array $outlet = [],
        #[Cli\Flag('Keep available readings on recoverable errors and exit with code 1')]
        bool $allowPartial = false,
    ): int {
        $sample = $this->pdu($args)->getTelemetry($outlet ?: null, allowPartial: $allowPartial);
        $this->output->telemetry($sample);
        foreach ($sample->errors as $error) {
            $target = $error->outletNumber === null ? 'device/shared' : "outlet $error->outletNumber";
            $metrics = implode(', ', array_column($error->metrics, 'value'));
            $this->err->writeLine("Failed to read $metrics on $target (" . $error->cause::class . ').', 'red');
        }
        return $sample->isComplete ? 0 : 1;
    }

    public static function positive(mixed $value): int
    {
        return Normalizers::int($value, min: 1);
    }

    private function pdu(ParseResult $args): ApcPdu
    {
        return $this->client($args)->pdu($args->get('--pdu'));
    }

    private function client(ParseResult $args): ApcPduClient
    {
        return $this->client ?? Connection::fromDirectory('.', $args->get('--v1') === true);
    }
}
