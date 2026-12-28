# CHANGELOG MODULE DISTANCE FOR [DOLIBARR ERP CRM](https://www.dolibarr.org)

## Unreleased

- Compute the distances from each establishment (HRM module) and show the ones of the establishment of the user. Disable then enable the module to update the database.
- Thirdparty card: show the road distance next to the car duration.
- Geocoding: when an address is unknown as typed (PO box, Cedex, several lines, "1, street"...), try simplified versions of it.
- Thirdparty tooltip: show the same distance/duration line. Disable then enable the module to activate it.
- Allow Nominatim and OSRM servers hosted on the local network, and log why a call to a server failed.
- Setup: fix the country of the reference address, lost or saved with the wrong code.
- Add Spanish, Italian and German translations.
- Remove the usage statistics ping sent on module activation.
- Group the module in a dedicated "Modules disQutons" family on the modules setup page.

## 1.0

Initial version
