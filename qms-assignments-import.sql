-- Biolab_QMS: kullanıcı görev atamalarını (qms_user_assignment) yükler. Yerel verinin karşılığıdır.
-- Kullanıcı, departman ve pozisyon kimlikleri sunucuda yerelle aynı olduğu için doğrudan kullanılır;
-- lokasyon (şube) kimlikleri farklı olduğundan ada göre eşlenir. Tekrar çalıştırılsa kopya üretmez.
-- Çalıştırmadan önce SSMS'te veritabanının Biolab_QMS olduğundan emin olun.
USE Biolab_QMS;
GO

DECLARE @Company BIGINT = (SELECT COMPANY_ID FROM mng_company WHERE CODE = N'BIOLAB');
DECLARE @Now DATETIME2(6) = SYSDATETIME();

DECLARE @A TABLE (USERNAME NVARCHAR(100), DEPARTMENT_ID BIGINT, POSITION_ID BIGINT, LOCATION_NAME NVARCHAR(200) NULL, VALID_FROM DATE);
INSERT INTO @A (USERNAME, DEPARTMENT_ID, POSITION_ID, LOCATION_NAME, VALID_FROM) VALUES
    (N'didem.azak',  4,  3,  N'HAKAN OSGB', '2026-11-03'),   -- Kalite Yönetimi / Kalite Uzmanı
    (N'ssadmin',     5,  4,  N'HAKAN OSGB', '2026-11-03'),   -- İş Sağlığı ve Güvenliği / İSG Uzmanı
    (N'test.mudur',  4,  19, N'HAKAN OSGB', '2026-11-03'),   -- Kalite Yönetimi / Laboratuvar Müdürü
    (N'test.numune', 35, 39, NULL,          '2026-11-30'),   -- Numune Alma / Numune Alma Personeli
    (N'test.ik',     36, 40, NULL,          '2026-11-30');   -- İnsan Kaynakları / İK Uzmanı

INSERT INTO qms_user_assignment (USER_ID, COMPANY_ID, DEPARTMENT_ID, POSITION_ID, LOCATION_ID, VALID_FROM, VALID_TO, REASON, C_AT, ACTIVE_FL, RECORD_FL)
SELECT u.USER_ID, @Company, a.DEPARTMENT_ID, a.POSITION_ID,
       (SELECT TOP 1 l.LOCATION_ID FROM qms_location l WHERE l.COMPANY_ID = @Company AND l.LOCATION_NAME = a.LOCATION_NAME COLLATE Turkish_CI_AS AND l.RECORD_FL > 0),
       a.VALID_FROM, NULL, N'Sunucuya aktarım', @Now, 'Y', 1
  FROM @A a
  JOIN mng_user u ON u.USERNAME = a.USERNAME COLLATE Turkish_CI_AS
 WHERE EXISTS (SELECT 1 FROM qms_department d WHERE d.DEPARTMENT_ID = a.DEPARTMENT_ID)
   AND EXISTS (SELECT 1 FROM qms_position p WHERE p.POSITION_ID = a.POSITION_ID)
   AND NOT EXISTS (SELECT 1 FROM qms_user_assignment x WHERE x.USER_ID = u.USER_ID AND x.VALID_TO IS NULL AND x.RECORD_FL > 0);

SELECT u.USERNAME, d.DEPARTMENT_NAME, p.POSITION_NAME, l.LOCATION_NAME
  FROM qms_user_assignment x
  JOIN mng_user u ON u.USER_ID = x.USER_ID
  JOIN qms_department d ON d.DEPARTMENT_ID = x.DEPARTMENT_ID
  JOIN qms_position p ON p.POSITION_ID = x.POSITION_ID
  LEFT JOIN qms_location l ON l.LOCATION_ID = x.LOCATION_ID
 WHERE x.VALID_TO IS NULL AND x.RECORD_FL > 0
 ORDER BY u.USERNAME;
