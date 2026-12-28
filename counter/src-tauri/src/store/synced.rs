//! The tables a counter pulls (ADR 0038), as the local database keeps them
//! (A3-2). One entry per payload name in the server's
//! `App\Sync\SyncTables::PAYLOAD`, with the same columns and types; the
//! local table has the payload's name. `customers` leaves out
//! `is_customer`: a party that isn't a customer is dropped, not kept.
//!
//! The recorded pull answers in `server/tests/Fixtures/sync` carry every
//! table and column. The server's `PullFixtureTest` holds them to
//! `SyncTables::PAYLOAD`, and this crate's tests hold them to this list and
//! to the migrations, so a column added on one side fails a test on the
//! other.

/// A column's type in a pull, as `SyncTables` names it.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Kind {
    /// `s`: text.
    Text,
    /// `i`: a whole number (paise, counts).
    Integer,
    /// `b`: true or false, kept as 1 or 0.
    Bool,
    /// `d`: a decimal, sent and kept as text ("12.500"), never a float.
    Decimal,
    /// `j`: JSON, kept as its text.
    Json,
    /// `t`: a UTC timestamp, `2026-12-26T10:15:00Z`.
    Timestamp,
    /// `date`: a calendar date, `2026-12-26`.
    Date,
}

pub struct Table {
    /// The payload's name, which is also the local table's.
    pub name: &'static str,
    /// The columns after `id`, in the server's order.
    pub columns: &'static [(&'static str, Kind)],
}

use Kind::{
    Bool as B, Date as D8, Decimal as D, Integer as I, Json as J, Text as S, Timestamp as T,
};

/// In the server's order, which is parents first. Nothing here relies on
/// that order: a child may arrive a pull before its parent (ADR 0038 §7).
pub const TABLES: &[Table] = &[
    Table {
        name: "units",
        columns: &[
            ("name", S),
            ("symbol", S),
            ("uqc_code", S),
            ("decimals", I),
            ("system_key", S),
            ("archived_at", T),
        ],
    },
    Table {
        name: "unit_conversions",
        columns: &[
            ("from_unit_id", S),
            ("to_unit_id", S),
            ("factor", D),
            ("system_key", S),
            ("archived_at", T),
        ],
    },
    Table {
        name: "tax_rates",
        columns: &[
            ("name", S),
            ("kind", S),
            ("slab_unit", S),
            ("system_key", S),
            ("archived_at", T),
        ],
    },
    Table {
        name: "tax_rate_versions",
        columns: &[
            ("tax_rate_id", S),
            ("effective_from", D8),
            ("rate", D),
            ("cess_rate", D),
            ("slab_threshold_paise", I),
            ("rate_above", D),
        ],
    },
    Table {
        name: "item_categories",
        columns: &[("name", S), ("parent_id", S), ("archived_at", T)],
    },
    Table {
        name: "brands",
        columns: &[("name", S), ("archived_at", T)],
    },
    Table {
        name: "items",
        columns: &[
            ("name", S),
            ("kind", S),
            ("category_id", S),
            ("brand_id", S),
            ("hsn_code", S),
            ("tax_rate_id", S),
            ("base_unit_id", S),
            ("prices_include_tax", B),
            ("archived_at", T),
        ],
    },
    Table {
        name: "item_variants",
        columns: &[
            ("item_id", S),
            ("sku", S),
            ("options", J),
            ("mrp_paise", I),
            ("sale_price_paise", I),
            ("is_default", B),
            ("archived_at", T),
        ],
    },
    Table {
        name: "item_packs",
        columns: &[
            ("item_id", S),
            ("unit_id", S),
            ("factor", D),
            ("purpose", S),
            ("price_paise", I),
            ("archived_at", T),
        ],
    },
    Table {
        name: "item_barcodes",
        columns: &[
            ("variant_id", S),
            ("pack_id", S),
            ("barcode", S),
            ("symbology", S),
            ("archived_at", T),
        ],
    },
    Table {
        name: "price_lists",
        columns: &[
            ("name", S),
            ("discount_basis_points", I),
            ("round_to_rupee", B),
            ("archived_at", T),
        ],
    },
    Table {
        name: "price_list_prices",
        columns: &[
            ("price_list_id", S),
            ("variant_id", S),
            ("pack_id", S),
            ("price_paise", I),
            ("archived_at", T),
        ],
    },
    Table {
        name: "customer_groups",
        columns: &[("name", S), ("price_list_id", S), ("archived_at", T)],
    },
    Table {
        name: "customers",
        columns: &[
            ("name", S),
            ("registration_type", S),
            ("gstin", S),
            ("state_code", S),
            ("customer_group_id", S),
            ("phone", S),
            ("credit_limit_paise", I),
            ("credit_days", I),
            ("anonymised_at", T),
            ("archived_at", T),
            // Only for a customer with a GSTIN; null otherwise (A5-0).
            ("address", S),
            ("city", S),
            ("pin_code", S),
        ],
    },
    Table {
        name: "company_directors",
        columns: &[("company_id", S), ("name", S), ("archived_at", T)],
    },
];

/// The table with this payload name, if this app keeps it.
pub fn table(name: &str) -> Option<&'static Table> {
    TABLES.iter().find(|table| table.name == name)
}
