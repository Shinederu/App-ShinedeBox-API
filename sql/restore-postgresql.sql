-- Sauvegarde antérieure uniquement. À exécuter hors ligne, AVANT réouverture.
-- Les révocations postérieures à cette sauvegarde ne sont pas connues.
UPDATE box.box_shares SET is_active = 0, updated_at = CURRENT_TIMESTAMP WHERE is_active = 1;
