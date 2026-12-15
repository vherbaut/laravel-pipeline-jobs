# Changelog

All notable changes to `vherbaut/laravel-pipeline-jobs` are documented in this file.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the project adheres to [Semantic Versioning](https://semver.org/).

## [Unreleased]

### Fixed

- Queued parallel groups no longer lose every sub step write when the cache store refuses to unserialize objects (`cache.serializable_classes = false`, the Laravel 13 default). Sub step contexts are now cached as serialized strings, and a cached value that cannot be read back raises `ContextSerializationFailed` instead of being silently ignored. The docs now state that queued parallel groups need a cache store shared by every worker.
