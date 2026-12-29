# Rotating the Data Key of Encrypted Fields

Encrypted fields are encrypted with a *data key*. By default that is `pimcore.encryption.secret`. To rotate it,
set `PIMCORE_ENCRYPTION_DATA_KEYS` to a ring of Defuse keys, separated by commas. The **first key writes**, every key in the
ring **reads**. The instance secret itself is not changed by this: it stays what it is and keeps binding the product key
to the instance.

## Procedure

> Rotation does not undo a leak. A key that was exposed has decrypted everything it ever could have. Rotating only
> limits what a key obtained *later* can read. Before you start, read
> [what stays readable with the retired key](#what-stays-readable-with-the-retired-key).

1. Generate the new key with `vendor/bin/generate-defuse-key`.
2. Set `PIMCORE_ENCRYPTION_DATA_KEYS=<new>,<old>` (the old key is `pimcore.encryption.secret` or the previous first key). From
   now on everything is written under the new key and everything written under the old one still reads.
3. Look first: `bin/console pimcore:encryption:rotate --dry-run --json` writes nothing and reports the encrypted-field
   definitions, the values and payloads that hold ciphertext, how many of them a run would leave with an older key and,
   per key and container, how many values still need it.
4. Back up the database, the version storage and the recycle bin storage, and know how you would restore them. The sweep
   rewrites ciphertext in place and there is no undo: a payload is rewritten through the ordinary version write
   (`VersionStorageAdapterInterface::save()`, the one every version save goes through), which is not atomic, and where a
   save touches one payload this sweep touches every one of them.
5. Run `bin/console pimcore:encryption:rotate`, in a process that has the same `var/classes` as the application. A process
   that cannot build a class definition cannot read that class's values; the run reports every definition and table it
   could not read and exits non-zero rather than counting them as zero. The sweep rewrites in place, without saving any
   element: no modification date moves and no version is added. It can be stopped and started again at any point; a value
   that is under the new key already is left alone.
6. Read the report. The old key can be removed from the ring once its count is zero for **every** container: `object`,
   `localizedfield`, `fieldcollection`, `objectbrick`, `block`, `classificationstore`, `version` and `recyclebin` — and
   only on a run whose report says `discovery_complete`. A definition or a table reported as **not scanned** was never read, so
   its container reports no count at all instead of a zero, and the command exits non-zero: a container nobody looked at
   cannot be told from one that holds nothing. A brick or field collection table whose class no longer exists is reported
   differently — `N tables matched no class and were not scanned`, named and counted without failing the run: nothing will
   read those rows through the application again, but whoever holds the retired key and a copy of the database still can,
   so the report names them and you decide.
   A payload the sweep could not verify is left untouched, named in the output and in the journal, and makes the command exit
   non-zero as well. A definition that is malformed (a field without a delegate, a Classification Store key without a
   delegate) is read but not rewritten: it is skipped and counted, and the values under it keep needing their key.

Keys are never passed on the command line. They come from the environment, or from a file given with `--keys-file`
that only its owner may read (`chmod 600`); the file is refused by name otherwise. A file replaces the ring of the
console process alone — the web and worker processes keep building theirs from the application configuration — so a
file whose **first key** that configuration does not hold is refused as well: the sweep would otherwise write data
normal requests cannot read. Pass `--allow-undeployed-key` when the ring is deployed somewhere this process cannot see
it. `--skip-payloads` leaves versions and recycle bin items as they are and reports how many of each still carry an
older key. Payload rewrites are re-read-and-compare rather than atomic — the payload is read again immediately before it
is written and left alone, named and counted, when it has changed, which narrows that window but does not close it — so
an element saved into an existing version or recycle bin item at exactly that moment can lose its save to the sweep's
rewrite, and an operator who cannot accept that runs `--skip-payloads` while editors are active and sweeps payloads in a
quiet period.

Every run appends one entry to the journal (`var/log/encryption-key-rotation.journal`, or `--journal`): the date, the key ids
that were current and retired, what was rewritten and skipped per container and the period the retired key was in use. That
period starts at `--retired-since=<Y-m-d>` when you pass it — a value in any other form aborts the run before it writes
anything — otherwise at the date of the rotation that made the retired key current, read back from this journal, and
the earliest of them when the ring retires more than one key — and at `null` when the journal does not hold that
rotation for **every** retired key: the window covers all of them, so one key the journal cannot date leaves it without
a start rather than claiming the earliest date it does hold. The age of the oldest object is not
evidence about when a key became current, so it is never used: for the first rotation of an instance, and whenever the
ring keeps a key no rotation of this journal made current, pass `--retired-since`.

## What stays readable with the retired key

The sweep rewrites the live database, versions and the recycle bin. It cannot reach anything that is a copy:

- backups
- binary logs
- replicas
- filesystem snapshots
- version and recycle bin payloads that were not swept (`--skip-payloads`, or reported as left)

Whoever holds the retired key and one of these can still read what was in them. Treat those copies as exposed until they
are expired, and do not remove the retired key from your key management until you have decided that.
