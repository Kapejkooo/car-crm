# Car CRM

A small CRM for used-car leads: **cars** (leads), **dealers** (contacts) and an **activity log** (calls, e-mails, viewings), with a pipeline board from *new* to *bought*.

**Live demo:** https://kapejkostudio.de/projects/car-crm/

![Pipeline](docs/pipeline.png)

## Why I built it
While looking for a used car I compared dozens of listings from different dealers. Spreadsheets got messy fast, so I built a small CRM for it. The 10 demo cars are real dealer listings from that search (Kleinanzeigen, November 2026); phone numbers are not stored and the cars may be sold by now.

## Features
- Pipeline board: Neu → Angefragt → Besichtigt → Verhandelt → Gekauft / Abgelehnt
- Car list with search, status filter and sortable columns
- Dealers with rating and number of cars
- Activity log per car; status changes are logged automatically
- Dashboard: total cars, average price, average mileage, open leads
- CSV export (opens correctly in Excel, umlauts included)
- German / English interface
- "Reset demo" restores the 10 sample cars

## Tech
| Part | Used |
|---|---|
| Backend | PHP 7.4+ (no framework), JSON API |
| Database | SQLite via PDO, 3 tables with foreign keys |
| Frontend | Plain JavaScript (one class), HTML, CSS, no build step |

```
api.php      JSON API: validation, prepared statements, seed data, CSV export
index.html   UI: pipeline, list, dealers, edit dialog, DE/EN
data/        SQLite database (created on first request, blocked from the web)
```

**Database schema**
```
dealers(id, name, city, type, rating, notes)
cars(id, make, model, body, year, km, price, fuel, tuv_until, status, score,
     dealer_id → dealers.id, source_url, notes, created, updated)
activities(id, car_id → cars.id, type, note, created)
```

**Security basics:** every query is a prepared statement, all input is validated on the server (lengths, number ranges, allowed values, only http/https links), user text is rendered with `textContent` (no XSS), and the database folder is blocked by `.htaccess`.

## Run it
Any webspace with PHP and SQLite: upload the folder, open `index.html`. Locally:
```bash
php -S localhost:8000
# open http://localhost:8000
```

## API
| Request | Does |
|---|---|
| `GET api.php?a=all` | cars, dealers, activities, stats |
| `POST api.php?a=save_car` | create (no id) or update a car |
| `POST api.php?a=delete_car` | delete a car |
| `POST api.php?a=add_activity` | add a call / e-mail / viewing / note |
| `POST api.php?a=save_dealer` | create or update a dealer |
| `POST api.php?a=reset` | restore the demo data |
| `GET api.php?a=export` | CSV download |

---
Made by [Kacper Nowochodzki](https://github.com/Kapejkooo) · [Kapejko Studios](https://kapejkostudio.de)
