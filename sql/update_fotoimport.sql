ALTER TABLE verarbeitungsauftraege
    ADD COLUMN IF NOT EXISTS originalbild VARCHAR(255) NULL,
    ADD COLUMN IF NOT EXISTS bild_pdf_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL;
