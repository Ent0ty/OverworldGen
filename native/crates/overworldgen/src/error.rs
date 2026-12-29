//! Engine error types.

use std::fmt;

/// Errors returned by the public API.
#[derive(Debug, thiserror::Error)]
pub enum Error {
    /// Invalid configuration or invalid generator spec.
    #[error("invalid configuration: {0}")]
    Config(String),
    /// The mapping table is unreadable or inconsistent.
    #[error("mapping error: {0}")]
    Mapping(String),
    /// Error from `chunkgen`.
    #[error("worldgen error: {0}")]
    Worldgen(#[from] chunkgen::Error),
    /// `chunkgen` panicked; the chunk store was discarded.
    #[error("worldgen panicked: {0}")]
    Panic(String),
    /// A blob could not be decoded.
    #[error("invalid chunk blob: {0}")]
    Blob(String),
    /// I/O error (datapack, mapping file).
    #[error("i/o error: {0}")]
    Io(#[from] std::io::Error),
}

pub type Result<T> = std::result::Result<T, Error>;

impl Error {
    pub(crate) fn config(msg: impl fmt::Display) -> Self {
        Self::Config(msg.to_string())
    }

    pub(crate) fn mapping(msg: impl fmt::Display) -> Self {
        Self::Mapping(msg.to_string())
    }
}