CREATE DATABASE IF NOT EXISTS picktix CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE picktix;

CREATE TABLE IF NOT EXISTS users (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  last_name     VARCHAR(100) NOT NULL,
  first_name    VARCHAR(100) NOT NULL,
  middle_name   VARCHAR(100) NULL,
  email         VARCHAR(190) NOT NULL UNIQUE,
  password_hash VARCHAR(255) NOT NULL,
  created_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

DROP PROCEDURE IF EXISTS picktix_split_user_names;
DELIMITER $$
CREATE PROCEDURE picktix_split_user_names()
BEGIN
  IF EXISTS (SELECT 1 FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'name') THEN
    ALTER TABLE users ADD COLUMN IF NOT EXISTS last_name   VARCHAR(100) NOT NULL DEFAULT '' AFTER id;
    ALTER TABLE users ADD COLUMN IF NOT EXISTS first_name  VARCHAR(100) NOT NULL DEFAULT '' AFTER last_name;
    ALTER TABLE users ADD COLUMN IF NOT EXISTS middle_name VARCHAR(100) NULL AFTER first_name;
    UPDATE users SET
      first_name  = SUBSTRING_INDEX(TRIM(`name`), ' ', 1),
      last_name   = IF(LOCATE(' ', TRIM(`name`)) > 0, SUBSTRING_INDEX(TRIM(`name`), ' ', -1), ''),
      middle_name = NULLIF(TRIM(IF(LOCATE(' ', TRIM(`name`)) > 0,
                      SUBSTRING(TRIM(`name`), LENGTH(SUBSTRING_INDEX(TRIM(`name`), ' ', 1)) + 1,
                                LENGTH(TRIM(`name`)) - LENGTH(SUBSTRING_INDEX(TRIM(`name`), ' ', 1))
                                                     - LENGTH(SUBSTRING_INDEX(TRIM(`name`), ' ', -1))),
                      '')), '');
    ALTER TABLE users DROP COLUMN `name`;
  END IF;
END$$
DELIMITER ;
CALL picktix_split_user_names();
DROP PROCEDURE picktix_split_user_names;

CREATE TABLE IF NOT EXISTS movies (
  id       INT UNSIGNED PRIMARY KEY,
  title    VARCHAR(150) NOT NULL,
  genre    VARCHAR(30)  NOT NULL,
  rating   VARCHAR(10)  NOT NULL,
  runtime  VARCHAR(20)  NOT NULL,
  color1   CHAR(7)      NOT NULL,
  color2   CHAR(7)      NOT NULL,
  poster   VARCHAR(255) NULL,
  synopsis TEXT         NOT NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS showtimes (
  id        INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  movie_id  INT UNSIGNED NOT NULL,
  show_date DATE         NOT NULL,
  show_time VARCHAR(10)  NOT NULL,
  hall      VARCHAR(20)  NOT NULL DEFAULT 'Hall 1',
  UNIQUE KEY uq_movie_date_time (movie_id, show_date, show_time),
  FOREIGN KEY (movie_id) REFERENCES movies(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS reservations (
  id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  code           VARCHAR(12)  NOT NULL UNIQUE,
  user_id        INT UNSIGNED NULL,
  movie_id       INT UNSIGNED NOT NULL,
  show_date      DATE         NOT NULL,
  show_time      VARCHAR(10)  NOT NULL,
  hall           VARCHAR(20)  NOT NULL DEFAULT 'Hall 1',
  customer_name  VARCHAR(100) NOT NULL,
  customer_email VARCHAR(190) NOT NULL,
  seat_count     INT UNSIGNED NOT NULL,
  price_each     DECIMAL(10,2) NOT NULL,
  total          DECIMAL(10,2) NOT NULL,
  status         ENUM('reserved','confirmed','cancelled','expired') NOT NULL DEFAULT 'reserved',
  created_at     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (user_id)  REFERENCES users(id)  ON DELETE SET NULL,
  FOREIGN KEY (movie_id) REFERENCES movies(id)
) ENGINE=InnoDB;

-- One row per reserved seat. The UNIQUE key makes double reservations impossible.
CREATE TABLE IF NOT EXISTS reservation_seats (
  id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  reservation_id INT UNSIGNED NOT NULL,
  movie_id   INT UNSIGNED NOT NULL,
  show_date  DATE         NOT NULL,
  show_time  VARCHAR(10)  NOT NULL,
  seat_id    VARCHAR(4)   NOT NULL,
  UNIQUE KEY uq_seat (movie_id, show_date, show_time, seat_id),
  FOREIGN KEY (reservation_id) REFERENCES reservations(id) ON DELETE CASCADE
) ENGINE=InnoDB;


ALTER TABLE reservations ADD COLUMN IF NOT EXISTS status ENUM('reserved','confirmed','cancelled','expired') NOT NULL DEFAULT 'reserved';
ALTER TABLE showtimes ADD COLUMN IF NOT EXISTS show_date DATE NOT NULL DEFAULT '2026-10-24';
ALTER TABLE showtimes ADD COLUMN IF NOT EXISTS hall VARCHAR(20) NOT NULL DEFAULT 'Hall 1';
ALTER TABLE reservations ADD COLUMN IF NOT EXISTS show_date DATE NOT NULL DEFAULT '2026-10-24';
ALTER TABLE reservations ADD COLUMN IF NOT EXISTS hall VARCHAR(20) NOT NULL DEFAULT 'Hall 1';
ALTER TABLE reservation_seats ADD COLUMN IF NOT EXISTS show_date DATE NOT NULL DEFAULT '2026-10-24';
-- Old rows have no real unique key across dates yet; drop and recreate it so multiple dates work correctly.
ALTER TABLE showtimes DROP INDEX IF EXISTS uq_movie_time;
ALTER TABLE showtimes ADD UNIQUE KEY IF NOT EXISTS uq_movie_date_time (movie_id, show_date, show_time);
ALTER TABLE reservation_seats DROP INDEX IF EXISTS uq_seat;
ALTER TABLE reservation_seats ADD UNIQUE KEY IF NOT EXISTS uq_seat (movie_id, show_date, show_time, seat_id);

-- ---- Movies ----
INSERT IGNORE INTO movies (id,title,genre,rating,runtime,color1,color2,poster,synopsis) VALUES
(1,'Escape','Action','PG-13','1h 34m','#4A4A4A','#1B1B1B','posters/escape.jpg','A soldier makes a desperate run for the border, with a determined officer close behind him.'),
(2,'The Gangster, the Cop, the Devil','Action','R','1h 49m','#4A4A4A','#1B1B1B','posters/the-gangster-the-cop-the-devil.jpg','A cop and a crime boss reluctantly team up to hunt a serial killer who has survived both of them.'),
(3,'John Wick','Action','R','1h 41m','#4A4A4A','#1B1B1B','posters/john-wick.jpg','A retired hitman comes out of hiding to settle a very personal score with the criminals who wronged him.'),
(4,'Suzume','Anime','PG','2h 02m','#B8452E','#4A160C','posters/suzume.jpg','A teenage girl travels across Japan closing mysterious doors that let disaster slip through.'),
(5,'Your Name','Anime','PG','1h 46m','#B8452E','#4A160C','posters/your-name.jpg','Two strangers who keep swapping bodies try to find each other before time runs out.'),
(6,'A Whisker Away','Anime','PG','1h 44m','#B8452E','#4A160C','posters/a-whisker-away.jpg','A girl who turns into a cat to be near her crush learns that hiding has a price.'),
(7,'Johnny English Strikes Again','Comedy','PG','1h 29m','#5C7A3A','#293818','posters/johnny-english-strikes-again.jpg','A bumbling retired spy is called back when a cyber attack exposes every active agent.'),
(8,'Grown Ups','Comedy','PG-13','1h 42m','#5C7A3A','#293818','posters/grown-ups.jpg','Childhood friends reunite for a summer weekend and act like kids all over again.'),
(9,'White Chicks','Comedy','PG-13','1h 49m','#5C7A3A','#293818','posters/white-chicks.jpg','Two FBI agents go undercover in the most unexpected disguise to protect a pair of heiresses.'),
(10,'Meet, Greet & Bye','Drama','PG','1h 55m','#B8862E','#5E4213','posters/meet-greet-and-bye.jpg','A family''s reunion turns into a heartfelt reckoning with love, distance and letting go.'),
(11,'Birthday','Drama','PG-13','2h 00m','#B8862E','#5E4213','posters/birthday.jpg','A grieving family finally gathers to remember a son and brother they have not been able to talk about.'),
(12,'Minari','Drama','PG-13','1h 55m','#B8862E','#5E4213','posters/minari.jpg','A Korean-American family starts over on an Arkansas farm, chasing a dream that tests them all.'),
(13,'Don''t Breathe','Horror','R','1h 28m','#8C1F28','#3A1216','posters/dont-breathe.jpg','Three burglars break into a blind man''s house and find they are the ones being hunted.'),
(14,'Oculus','Horror','R','1h 44m','#8C1F28','#3A1216','posters/oculus.jpg','Siblings try to prove that an antique mirror is behind the tragedy that broke their family.'),
(15,'Rings','Horror','PG-13','1h 42m','#8C1F28','#3A1216','posters/rings.jpg','A curse tied to a cursed video tape spreads, and a young woman digs into its dark origin.'),
(16,'How to Lose a Guy in 10 Days','Romance','PG-13','1h 56m','#B84A6E','#4A1A2C','posters/how-to-lose-a-guy-in-10-days.jpg','A writer tries to drive a man away in ten days while he bets he can make her fall for him.'),
(17,'La La Land','Romance','PG-13','2h 08m','#B84A6E','#4A1A2C','posters/la-la-land.jpg','A jazz pianist and an aspiring actress chase their dreams and fall in love in Los Angeles.'),
(18,'We Live in Time','Romance','R','1h 47m','#B84A6E','#4A1A2C','posters/we-live-in-time.jpg','A couple''s love story unfolds out of order across the joys and hardships of a shared life.'),
(19,'Dune','Sci-Fi','PG-13','2h 35m','#2E5C6B','#12262D','posters/dune.jpg','A young heir is thrust into a war over the desert planet that holds the universe''s most precious resource.'),
(20,'Interstellar','Sci-Fi','PG-13','2h 49m','#2E5C6B','#12262D','posters/interstellar.jpg','Explorers travel through a wormhole in search of a new home for a dying Earth.'),
(21,'Solitary','Sci-Fi','PG-13','1h 40m','#2E5C6B','#12262D','posters/solitary.jpg','A lone crew member awakens aboard a ship and slowly uncovers why he is the only one left.');

-- ---- Showtimes: each film plays on two dates, with a hall assigned per showing ----
INSERT IGNORE INTO showtimes (movie_id,show_date,show_time,hall) VALUES
(1,'2026-10-31','12:30 PM','Hall 2'),
(1,'2026-10-31','9:15 PM','Hall 3'),
(1,'2026-11-01','4:00 PM','Hall 4'),
(2,'2026-11-07','1:15 PM','Hall 3'),
(2,'2026-11-07','8:50 PM','Hall 4'),
(2,'2026-11-08','5:30 PM','Hall 1'),
(3,'2026-10-24','2:00 PM','Hall 4'),
(3,'2026-10-24','9:45 PM','Hall 1'),
(3,'2026-10-25','6:30 PM','Hall 2'),
(4,'2026-10-31','3:00 PM','Hall 1'),
(4,'2026-11-01','7:30 PM','Hall 3'),
(5,'2026-11-07','2:30 PM','Hall 2'),
(5,'2026-11-07','8:40 PM','Hall 3'),
(5,'2026-11-08','6:00 PM','Hall 4'),
(6,'2026-10-24','1:00 PM','Hall 3'),
(6,'2026-10-25','4:30 PM','Hall 1'),
(7,'2026-10-31','12:00 PM','Hall 4'),
(7,'2026-10-31','6:45 PM','Hall 1'),
(7,'2026-11-01','3:15 PM','Hall 2'),
(8,'2026-11-07','2:10 PM','Hall 1'),
(8,'2026-11-07','8:00 PM','Hall 2'),
(8,'2026-11-08','5:20 PM','Hall 3'),
(9,'2026-10-24','1:30 PM','Hall 2'),
(9,'2026-10-24','7:50 PM','Hall 3'),
(9,'2026-10-25','4:45 PM','Hall 4'),
(10,'2026-10-31','3:30 PM','Hall 3'),
(10,'2026-11-01','6:20 PM','Hall 1'),
(11,'2026-11-07','2:45 PM','Hall 4'),
(11,'2026-11-07','9:00 PM','Hall 1'),
(11,'2026-11-08','6:10 PM','Hall 2'),
(12,'2026-10-24','1:20 PM','Hall 1'),
(12,'2026-10-24','7:35 PM','Hall 2'),
(12,'2026-10-25','4:40 PM','Hall 3'),
(13,'2026-10-31','4:15 PM','Hall 2'),
(13,'2026-10-31','9:45 PM','Hall 3'),
(13,'2026-11-01','7:00 PM','Hall 4'),
(14,'2026-11-07','3:40 PM','Hall 3'),
(14,'2026-11-07','9:30 PM','Hall 4'),
(14,'2026-11-08','6:50 PM','Hall 1'),
(15,'2026-10-24','5:00 PM','Hall 4'),
(15,'2026-10-25','8:15 PM','Hall 2'),
(16,'2026-10-31','1:45 PM','Hall 1'),
(16,'2026-10-31','8:20 PM','Hall 2'),
(16,'2026-11-01','5:10 PM','Hall 3'),
(17,'2026-11-07','2:20 PM','Hall 2'),
(17,'2026-11-07','9:10 PM','Hall 3'),
(17,'2026-11-08','6:05 PM','Hall 4'),
(18,'2026-10-24','3:10 PM','Hall 3'),
(18,'2026-10-25','6:40 PM','Hall 1'),
(19,'2026-10-31','12:45 PM','Hall 4'),
(19,'2026-10-31','8:10 PM','Hall 1'),
(19,'2026-11-01','4:30 PM','Hall 2'),
(20,'2026-11-07','1:00 PM','Hall 1'),
(20,'2026-11-07','8:45 PM','Hall 2'),
(20,'2026-11-08','5:00 PM','Hall 3'),
(21,'2026-10-24','3:50 PM','Hall 2'),
(21,'2026-10-25','7:25 PM','Hall 4');

