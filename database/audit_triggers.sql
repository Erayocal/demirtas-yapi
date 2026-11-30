-- İşlem kaydı değiştirilemez/silinemez: uygulama kodunda böyle bir sorgu yok; veritabanı da reddeder.
-- (Tetikleyici oluşturma yetkisi olmayan ortamlarda setup bu adımı uyarıyla atlar.)
DROP TRIGGER IF EXISTS audit_logs_no_update;
CREATE TRIGGER audit_logs_no_update BEFORE UPDATE ON audit_logs FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Islem kaydi degistirilemez';
DROP TRIGGER IF EXISTS audit_logs_no_delete;
CREATE TRIGGER audit_logs_no_delete BEFORE DELETE ON audit_logs FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Islem kaydi silinemez';
