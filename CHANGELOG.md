# Changelog

All Notable changes to the library will be documented in this file

## [Unreleased]

## [2.0.0-rc.1] - 2026-12-21

First fork prerelease, based on upstream [v1.5.0](https://github.com/PHP-FFMpeg/PHP-FFMpeg/releases/tag/v1.5.0) (`e0c4446`). Fork versions are independent of upstream and the record protocol.

### Added

- Typed HLS VOD workflow, fMP4 validation, CTR-HMAC packaging and a browser player with Worker authentication and decryption.
- V2 single-file BYTERANGE packaging per rendition alongside the default multi-file layout. V1 remains a separate format.
- [Evidence and decisions](doc/README.md), compatibility boundaries, offline documentation checks and a [release checklist](doc/specs/SDD-20261221-fork-releases.md).

### Changed

- CI covers PHP 8.0 through 8.6 with Ubuntu FFmpeg and lowest/stable dependency sets. Install the candidate via the [fork VCS repository](README.md#installation).
- Upstream MIT terms and [fork-specific terms](LICENSE-ADDITIONS) apply to their respective contributions.

### Known limitations

- Custom playback requires the matching player and Worker. Single-file delivery requires 64-bit PHP, correct HTTP ranges and strong ETags. See [external validation still pending](doc/compliance/compatibility-matrix.md).

## Upstream history

## 1.0.1 - 2022-02-22

- Added configuration key to customize the temporary directory used for passes.
- Fix for the path of the default `ffmpeg-passes*` temporary directory.

## 1.0.0 - 2022-02-09

Upgraded dependencies, integrated the Alchemy Binary library, and dropped support for anything below PHP 8.0

- Support for Symfony 5.4 and 6.0
- Support for `psr/log` v3
- GitHub actions against FFmpeg 4.4 and 5.0
- Integrated the Alchemy Binary library
- Replaced `neutron/temporary-filesystem` with `spatie/temporary-directory`
- PHPUnit 9.5
- Removed Silex Service Provider
- Removed the auto-generated docs
- Removed support for anything below PHP 8.0
