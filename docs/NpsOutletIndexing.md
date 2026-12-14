# Outlet indexing in mixed NPS groups

The library supports homogeneous Network Port Sharing (NPS) groups. **Avoid outlet reads and
writes in mixed groups.** How AP8XXX firmware assigns table indexes when total, switched or
metered outlet counts differ remains unverified on hardware.

## Why the index matters

For a [homogeneous group](APC_PDU_AP8XXX_OID_Reference.md#network-port-sharing-nps), the library
calculates the SNMP index as `(pduIndex - 1) × outletsPerPdu + outletNumber`. It uses the total
outlet count of the selected PDU. With 24 outlets per PDU, outlet 5 on row 2 has index 29.

### Different total outlet counts

Suppose row 1 has 12 outlets and row 2 has 24, all metered. For outlet 5 on row 2, the
library calculates `24 + 5 = 29`. If the firmware numbers entries consecutively across
PDUs, the index would be `12 + 5 = 17` and index 29 would identify outlet 17 on row 2.
Under that assumption a power reading could look valid while belonging to another outlet.

Once the same SNMP provider has seen both totals, `$pdu->outlet(5)->getPower()` and
`$pdu->outlet(5)->setName('Server')` on row 2 both throw `InvalidResponseException` before
sending a request for index 29. Selecting row 2 alone does not fetch the count on row 1.
Device-level readings such as `$pdu->getPower()` use the PDU row directly and remain available.

### Equal totals with different switched or metered counts

Consider a **simulated** group with 24 outlets per PDU, 12 switched outlets on row 1 and
24 on row 2. The count alone cannot identify which outlets on row 1 support switching.
It also leaves two possible ways to index the switched control table.

| How firmware might allocate indexes for row 1 | Index for row 2, outlet 5 |
| --- | --- |
| Reserve a position for each physical outlet | 24 + 5 = 29 |
| Allocate consecutive entries only for switched outlets | 12 + 5 = 17 |

The simulation confirms that the library selects 29. It cannot establish which outlet a real
device would address. If 29 identifies another valid outlet, the agent could accept the SET
without reporting an error. The same question applies independently to metered configuration.

## What the library checks

On the selected PDU, switching requires switched outlets. Names, links and thresholds use the
metered configuration table. A zero count for the required table raises
`UnsupportedOperationException`. A partial count raises `InvalidResponseException`.

Before an outlet GET, GETBULK or SET, the SNMP provider checks previously observed **total**
outlet counts on the selected and preceding rows. A conflicting total blocks the affected
request. Even with `allowPartial: true`, telemetry throws if it encounters this conflict,
including when an earlier batch already returned device measurements.

The provider does not probe other rows or compare their switched and metered counts. A successful
inventory read checks the metered status table and cannot establish the identity of a switched
control entry.

## Verify the mapping with read-only SNMP GETs

When a suitable group is available, follow the [live testing guidance](Development.md#before-deployment).
Use individual GETs with read-only access. No SET, reset or subtree walk is needed.

1. Record each model, firmware version, NPS row and Display ID. For each device row `r`,
   read the module ID and the total, switched and metered counts below.
2. For each candidate index `i`, read both the module ID and outlet number in the table
   under investigation. Check indexes 17 and 29 in metered status for the power example
   and in switched control for the switching example.
   For metered configuration, derive the candidates from the metered counts separately.
3. Compare the returned pair with the target PDU's Display ID and local outlet number.
   Record the exact OIDs and results, including missing entries. A missing response alone
   cannot establish the mapping. Keep conclusions specific to the tested models and firmware.

Append each suffix to `.1.3.6.1.4.1.318.1.1.26`. The [PowerNet MIB](powernet461.mib) defines
the columns. Schneider Electric's [NPS guide](https://www.se.com/us/en/faqs/FA164436/)
explains how the module ID identifies the PDU. Its Display ID can differ from its NPS row.

| Table | Module ID | Other columns |
| --- | --- | --- |
| Device properties | `.4.2.1.2.r` | Total `.4.2.1.4.r`, switched `.4.2.1.5.r`, metered `.4.2.1.6.r` |
| Metered status | `.9.4.3.1.2.i` | Outlet number `.9.4.3.1.4.i` |
| Switched control | `.9.2.4.1.2.i` | Outlet number `.9.2.4.1.4.i` |
| Metered configuration | `.9.4.1.1.2.i` | Outlet number `.9.4.1.1.4.i` |
