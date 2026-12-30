# CHANGELOG MODULE DISTANCE FOR [DOLIBARR ERP CRM](https://www.dolibarr.org)

## 1.2

- Translate the messages of the run log, of the scheduled job and of the mass computation (5 languages).
- Summary page: use the standard Dolibarr link and tooltip of the thirdparties.
- README: list the data sent to the geocoding and routing services.
- Minimum version is now Dolibarr 20 (tested from 20 to 24): the module did not work properly on older ones.
- Remove the unused template code, tests and SQL script.

## 1.1

**After updating, disable then enable the module**: the database has to be updated.

- Compute the distances from each establishment (HRM module) and show the ones of the establishment of the user.
- Thirdparty card: show the road distance next to the car duration.
- Geocoding: when an address is unknown as typed (PO box, Cedex, several lines, "1, street"...), try simplified versions of it.
- Thirdparty tooltip: show the same distance/duration line.
- Allow Nominatim and OSRM servers hosted on the local network, and log why a call to a server failed.
- Setup: fix the country of the reference address, lost or saved with the wrong code.
- Add Spanish, Italian and German translations.
- Remove the usage statistics ping sent on module activation.
- Group the module in a dedicated "Modules disQutons" family on the modules setup page.

## 1.0

Initial version
