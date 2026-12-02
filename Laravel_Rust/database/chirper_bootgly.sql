-- Copies the Laravel Rust app's migrated and seeded tables (10 authors, 200 chirps) into the
-- database the Bootgly app reads, so both servers serve the same rows.
CREATE DATABASE IF NOT EXISTS chirper_bootgly;
USE chirper_bootgly;
DROP TABLE IF EXISTS chirps;
DROP TABLE IF EXISTS authors;
CREATE TABLE authors LIKE chirper_rust.authors;
CREATE TABLE chirps LIKE chirper_rust.chirps;
ALTER TABLE chirps ADD CONSTRAINT chirps_author_id_foreign FOREIGN KEY (author_id) REFERENCES authors(id);
INSERT INTO authors SELECT * FROM chirper_rust.authors;
INSERT INTO chirps SELECT * FROM chirper_rust.chirps;
