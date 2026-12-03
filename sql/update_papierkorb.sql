-- Vor dem ersten Einsatz der Papierkorb-Funktion ausführen.
ALTER TABLE dokumente ADD COLUMN IF NOT EXISTS GeloeschtAm DATETIME NULL DEFAULT NULL AFTER Aenderungsdatum;
