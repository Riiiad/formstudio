CREATE TABLE tx_formstudio_domain_model_form (
    title varchar(255) DEFAULT '' NOT NULL,
    identifier varchar(255) DEFAULT '' NOT NULL,
    schema_json text,
    finishers_json text,
    styling_json text,
    translation_overlay_json text,
    submissions int(11) unsigned DEFAULT '0' NOT NULL,
    KEY identifier (identifier)
);

CREATE TABLE tx_formstudio_domain_model_submission (
    form int(11) unsigned DEFAULT '0' NOT NULL,
    payload_json text,
    ip_hash varchar(128) DEFAULT '' NOT NULL,
    retention_ttl int(11) unsigned DEFAULT '0' NOT NULL,
    KEY form (form),
    KEY retention_ttl (retention_ttl)
);

CREATE TABLE tt_content (
    tx_formstudio_form int(11) unsigned DEFAULT '0' NOT NULL,
    tx_formstudio_overrides text
);
