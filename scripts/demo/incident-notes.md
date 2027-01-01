Incident notes: file server outage, 12 November 2026
Written by Morgan Lee during the incident. Not cleaned up.

07:40 Sam: tickets from the sales team, shared drive S: not reachable.
07:45 checked the monitoring dashboard: FS01 red since 07:12, disk array alarm.
07:50 Alex on site. FS01 does not boot, RAID controller shows 2 failed disks.
07:55 told everyone by chat to save work locally. Stopped the nightly sync job
so it does not copy an empty share over the offsite copy.
08:10 decided: restore to the spare server FS02, not repair FS01 today.
08:15 Alex checked the last good backup: 11 Nov 23:00, checksum OK.
08:20 need the admin password vault entry for the backup console. Took 15 min
to find who has access. Must write this down.
08:40 restore started on FS02, about 900 GB.
10:05 restore done. Alex checked the file counts against the backup report.
10:15 changed the DNS alias files.example.com to FS02.
10:20 Sam tested S: from two laptops, OK. Sales confirmed.
10:30 started the nightly sync job again, pointed at FS02.
10:45 told everyone by chat that S: is back. Files saved after 23:00 yesterday
are lost, users must copy their local saves back.
Afternoon: ordered 2 new disks for FS01. Keep FS01 off until they arrive.

Things to do better:
- nobody knew who to call first, write a contact order
- the backup console password took too long, put it in the vault with 2 owners
- we had no checklist for the restore, Alex did it from memory
- test a restore every quarter, the last test was in March
- tell users earlier, the first message was 15 min late
