<?php

declare(strict_types=1);

use Bition\Software\BitLicense\LicenseGuids;
use Bition\Software\BitLicense\ShimHandover;

require_once __DIR__ . '/../bitLICENSEclient/libs/LicenseGuids.php';
require_once __DIR__ . '/libs/ShimHandover.php';

/**
 * The former license splitter "bitCONTROL License", reduced to a migration
 * shim (spec § 7). It licenses nothing: the bitLICENSE IO module does. Its
 * instances exist on installations of earlier releases; at the first start
 * after the update each of them makes sure one bitLICENSE instance exists
 * (named like the splitter, with its `Active` setting and a v2 service URL
 * carried over) and applies it, whereupon the IO moves the splitter's
 * children to itself and deletes the splitter. The properties and the
 * status variable keep their registration so existing configurations stay
 * readable; the v1 files under data/ stay inert until the contract step.
 *
 * Revalidate() keeps its name for scripts that still call it on a splitter
 * id; after the migration the instance is gone and the call fails, as the
 * release notes say.
 */
class bitCONTROLLicense extends IPSModuleStrict
{
    public const STATUS_HANDED_OVER = 102;
    public const STATUS_INACTIVE = 104;

    private const TIMER_HANDOVER = 'Handover';

    public function Create(): void
    {
        parent::Create();

        $this->RegisterPropertyBoolean('Active', true);
        $this->RegisterPropertyString('LicenseKey', '');
        $this->RegisterPropertyString('ServerUrl', '');
        $this->RegisterTimer('LicenseRevalidation', 0, 'BIT_Revalidate($_IPS[\'TARGET\']);');

        $this->RegisterVariableBoolean('Active', $this->Translate('Active'), '~Switch', 0);
        $this->EnableAction('Active');
    }

    public function ApplyChanges(): void
    {
        parent::ApplyChanges();

        $this->SetTimerInterval('LicenseRevalidation', 0);
        $this->RegisterMessage(0, IPS_KERNELSTARTED);
        $this->SetSummary($this->Translate('Replaced by bitLICENSE'));
        $this->SetStatus($this->ReadPropertyBoolean('Active') ? self::STATUS_HANDED_OVER : self::STATUS_INACTIVE);

        // Symcon applies every instance at start in KR_INIT, before the data
        // flow is up; the kernel-started message hands over then.
        if (IPS_GetKernelRunlevel() === KR_READY) {
            $this->Handover();
        }
    }

    public function MessageSink(int $TimeStamp, int $SenderID, int $Message, array $Data): void
    {
        if ($Message === IPS_KERNELSTARTED && IPS_InstanceExists($this->InstanceID)) {
            // Not inside the sink: creating and applying an instance is work for a thread of this instance.
            $this->RegisterOnceTimer(self::TIMER_HANDOVER, 'BIT_Handover($_IPS[\'TARGET\']);');
        }
    }

    /**
     * Step 2 of § 7.2: find or create the bitLICENSE instance and apply it,
     * which makes it migrate this splitter's children and delete this
     * instance. True when a bitLICENSE instance exists and was applied. Not named
     * `Migrate`, a hook of IPSModuleStrict (see the bitLICENSE module).
     */
    public function Handover(): bool
    {
        $plan = ShimHandover::plan(
            array_values(array_map('intval', IPS_GetInstanceListByModuleID(LicenseGuids::MODULE_IO))),
            IPS_GetName($this->InstanceID),
            $this->ReadPropertyBoolean('Active'),
            $this->ReadPropertyString('ServerUrl'),
        );

        if ($plan['create']) {
            $io = IPS_CreateInstance(LicenseGuids::MODULE_IO);
            IPS_SetName($io, $plan['name']);
            IPS_SetProperty($io, 'Active', $plan['active']);
            if ($plan['serverUrl'] !== null) {
                IPS_SetProperty($io, 'ServerUrl', $plan['serverUrl']);
            }
            $this->LogMessage('Created the bitLICENSE instance #' . $io . ' to take over this license splitter', KL_MESSAGE);
        } else {
            $io = $plan['io'];
        }

        return IPS_ApplyChanges($io);
    }

    /** Kept for scripts that call BIT_Revalidate on a splitter id; the shim licenses nothing. */
    public function Revalidate(): void
    {
        $this->SendDebug('License', 'This instance is replaced by bitLICENSE; nothing to revalidate here', 0);
    }

    public function ForwardData(string $JSONString): string
    {
        return (string) json_encode(['error' => 'Replaced by bitLICENSE']);
    }

    public function RequestAction(string $Ident, mixed $Value): void
    {
        if ($Ident === 'Active') {
            $this->SetValue('Active', (bool) $Value);
            IPS_SetProperty($this->InstanceID, 'Active', (bool) $Value);
            IPS_ApplyChanges($this->InstanceID);
        }
    }

    public function GetConfigurationForm(): string
    {
        return (string) json_encode([
            'elements' => [
                ['type' => 'CheckBox', 'name' => 'Active', 'caption' => $this->Translate('Active')],
                ['type' => 'Label', 'caption' => $this->Translate('This instance is replaced by the bitLICENSE module. Its children move to that module automatically, then this instance is deleted.'), 'bold' => true],
                ['type' => 'Label', 'caption' => $this->Translate('Licenses are activated on the bitLICENSE instance.'), 'italic' => true],
            ],
            'actions' => [
                ['type' => 'Button', 'caption' => $this->Translate('Migrate now'), 'onClick' => 'BIT_Handover($id);'],
            ],
            'status' => json_decode((string) file_get_contents(__DIR__ . '/form.json'), true)['status'],
        ]);
    }
}
