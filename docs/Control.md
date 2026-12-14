# Control outlets and reset meters

Use an account authorized for the specific change. `supportsWriting` on the PDU and each
outlet reports whether the adapter implements writes. It does not check account permissions.
No test write is sent. Every operation below sends at most one SET.

Before writing to an outlet in a Network Port Sharing group, verify that the PDUs have matching
total, switched and metered outlet counts. [Mixed NPS groups](NpsOutletIndexing.md) are unsupported.

```php
use Sunfox\ApcPdu\WriteUnconfirmedException;

$outlet = $pdu->outlet(5);
try {
    $outlet->turnOn();
} catch (WriteUnconfirmedException $failure) {
    $observed = $outlet->getState();
    // Compare the observed state with the intended change before deciding what to do.
}
```

`turnOn()`, `turnOff()` and `reboot()` send immediate commands 1, 2 and 3. Switched status
uses 1 for off and 2 for on. A reboot interrupts power. A later on state alone cannot
confirm a reboot. Check the device event log before considering another command.

| Operation | Scope |
| --- | --- |
| `setName(string $name)`, `setExternalLink(string $url)` | Selected outlet |
| `setLowLoadThreshold(int $watts)`, `setNearOverloadThreshold(int $watts)`, `setOverloadThreshold(int $watts)` | Selected outlet, whole watts |
| `$pdu->resetPeakPower()`, `$pdu->resetEnergy()` | Selected device |
| `$pdu->resetOutletsPeakPower()`, `$pdu->resetOutletsEnergy()` | Every outlet on the selected device |

All methods return `void`. Resets change the measurement baseline. Record the last reading first.
`WriteRejectedException` means a confirmed rejection. `AccessDeniedException` indicates
a confirmed permission failure. `WriteUnconfirmedException` means the change may have
taken effect. Read back the state or inventory, or check the counter and its `energyStartTime`
or `peakPowerStartTime` before considering a retry. The client's retries apply only to reads.
