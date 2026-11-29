# Duration meter example

Both versions are standalone Laravel packages. The consumer matrix installs them from the candidate feed and updates the same Composer application from 1.0.0 to 2.0.0. Each package advertises a second with scale 3. Version 1 reads canonical milliseconds such as `1250` for 1.250 seconds. Version 2 reads canonical microseconds at millisecond precision.

New work uses the current handler key. For existing work the host resolves the handler through Packman's meter slot using the stored snapshot, then passes the normalized quantity to Tariffler. Version 2 keeps the original handler and reads the existing Tariffler snapshot format.

To check retirement in a deployment, pause writers and set `example-meter.disable_v1` in Laravel config before compiling the Packman registry. The example checks the central store across spaces and refuses retirement while any snapshot references the original handler. Retained settled snapshots also keep the handler available for corrections.
