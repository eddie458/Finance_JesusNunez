# Personal Finance Tracker

React/Tailwind frontend and a PHP/PDO REST API built around a single ledger:
income enters an account, expenses leave it, and transfers move money between accounts.

## Run locally

1. Create a MySQL database and import `api/database/schema.sql`.
2. Copy `api/.env.example` to `api/.env` and set its database credentials.
3. Start the API from the repository root:

   ```sh
   php -S localhost:8000 api/router.php
   ```

4. Install and start the client:

   ```sh
   npm install
   npm run dev
   ```

The development server proxies `/api` requests to port 8000. Accounts are created by an administrator from the protected admin page.

## Administrator setup

Public registration is disabled. Apply the role migration once to an existing database:

```sh
mysql -u finance_app -p finance_tracker < api/database/migrations/001_admin_roles.sql
```

Then set the administrator credentials in `api/.env`:

```env
ADMIN_EMAIL=admin@example.com
ADMIN_PASSWORD=choose-a-strong-password
ADMIN_BASE_CURRENCY=MXN
```

On the next API request, the application creates that account (or promotes the matching existing account) to administrator. Updating `ADMIN_PASSWORD` updates that administrator’s password. The **Admin** button in the tracker opens `/admin/`, where administrators can create standard user accounts.

## Staying signed in

A sign-in lasts a week from your last visit, so you stay signed in as long as you open the tracker at least once a week. **Sign out** ends it right away.

Sign-ins are kept in the database’s `sessions` table, which the API creates the first time it needs it. If its database user isn’t allowed to create tables, run this migration once:

```sh
mysql -u finance_app -p finance_tracker < api/database/migrations/005_sessions.sql
```

Until that table exists, sign-ins use PHP’s session files, which many hosts clear after 24 idle minutes.

## Transactions that don’t change balances

To record income and expenses without linking them to an account, run this migration once on an existing database:

```sh
mysql -u finance_app -p finance_tracker < api/database/migrations/002_historical_expenses.sql
```

When adding a transaction, select **Don’t change account balances**. It is included in your history and insights but never changes an account balance. To make that the default for every new transaction, turn on **Start every new transaction this way** in the same window; it is saved to your profile, so it applies on every device. That switch needs this migration:

```sh
mysql -u finance_app -p finance_tracker < api/database/migrations/004_skip_balances_default.sql
```

## Updating an account balance

On the **Accounts** page, **Update balance** sets what an account holds now. The difference is saved as a **Balance adjustment** dated today, so earlier balances and net worth keep their history, and the change never counts as spending or income. It appears in **Transactions** as a transfer, and deleting it there undoes the change. For a credit card, enter the amount you owe.

**Edit** still changes the opening balance, which shifts the account’s whole history.

## Hiding expenses from insights

To let individual income or expenses be left out of the Insights charts on an existing database, run this migration once:

```sh
mysql -u finance_app -p finance_tracker < api/database/migrations/003_exclude_from_insights.sql
```

If your database has a different name (for example on shared hosting), run only the `ALTER TABLE` statement from that file.

On the Insights page, select a month or category to see the transactions behind it and switch any of them off, or use **Hide from insights** when adding or editing a transaction. Hidden transactions still change account balances, still count on the Overview page, and still count toward net worth and card use; they are only left out of the spending and cash-flow charts.

## Looking at one month in Insights

The **Month** filter at the top of the Insights page sets the month for the Spending and Cash flow tabs. You see that month’s spending pace against the month before, its expense breakdown and category pie, its income, spending and savings, and your net worth at its end. Charts that cover several months keep showing them and mark the chosen one. Selecting a month in a chart changes the filter too. **Cards** always shows the current statement.

## Refunds, one-off purchases and bank statements

Run this migration once on an existing database, before you deploy this version. The app reads the columns and table it adds, so it shows errors until the migration has run.

```sh
mysql -u finance_app -p finance_tracker < api/database/migrations/006_statements_and_refunds.sql
```

If your database has a different name (for example on shared hosting), run the file without its first line, `USE finance_tracker;`.

- **Refunds.** When a store gives money back, add it as income and choose the purchase under **Refund of**. The list offers expenses from the six months up to the refund’s date. A refund lowers what its purchase cost, in the purchase’s month and category, and never counts as income. Refunds can’t add up to more than the purchase, and a purchase with refunds has to stay an expense. Transactions shows **Refund of …** on the refund, and **Refunded in full** or how much was refunded on the purchase.
- **One-off purchases.** For a big purchase you don’t make every month, like a car, turn on **One-off purchase** when adding or editing an expense. It still changes balances, counts toward net worth and shows in Transactions, but the Overview and Insights keep it apart from day-to-day spending: the spending figures mention it in a note, the Spending tab lists it under **One-off purchases**, and the cash-flow table gives it its own column.
- **Bank details.** In the transaction form, **Bank details** holds the day your bank posted the transaction and, for a charge in another currency, the original amount and currency (for example 48.62 USD). **Amount** stays what your account was charged.
- **Statements.** On the Accounts page, **Statements** keeps each bank statement’s closing day and balance (for a credit card, the amount owed) and compares it with Fluent’s balance that day. Fluent counts a transaction on the day the bank posted it when you’ve entered that day, and on its own date otherwise. Each statement shows **Matches Fluent**, how far off it is, or **Before Fluent tracked this account** when it closes before the account’s first transaction. A difference usually means a transaction is missing or falls on the other side of the closing day.

## Exporting transactions

On the Transactions page, set any filters, select **Export**, and choose **CSV** or **JSON**. The page opens on the current month, so choose **All months** to see or export everything. The file holds every transaction that matches, not just the rows on screen. On the Insights page, select a month or category and use the download button in the list that opens to export the transactions behind it as CSV, including any hidden from insights.

In a CSV, amounts are signed like the ledger: expenses are negative, income is positive, and transfers are positive. Filter on the **Type** column before adding up a column that includes transfers. The CSV also says which purchases are one-off, which purchase a refund is for, the posting day, the original amount and currency, and where each transaction came from.

## Editing transactions in a file

Export as **JSON**, edit the file in a text editor or with a script, then select **Import** on the Transactions page and choose the file. Fluent checks the whole file first and lists every change it would make. Nothing is saved until you select **Import** in that list.

- An entry with an `id` updates that transaction, and only the fields that differ from your ledger. An entry can list just the fields to change, for example `{ "id": 412, "category": "Groceries" }`.
- An entry without an `id` is added as a new transaction, and needs at least `date`, `type` and `amount`. If it looks like one already in your ledger (same day, amount, accounts and description), the check says so, which catches a file imported twice.
- Transactions you leave out of the file stay as they are. Importing never deletes anything.
- If any entry has a problem, nothing is imported. The check lists each problem with the entry's position in the file and its id.
- Everything in the file is saved together, or nothing is. If your ledger changes between the check and the import, Fluent checks the file again and shows the new result instead of saving.
- Import a recent export. If you edit a transaction in the app after exporting, the file still has the old values, so the check lists them as changes and importing would undo your edit.

| Field | Value |
| --- | --- |
| `id` | The transaction's number. Leave it out for a new transaction. |
| `date` | The day, written like `2026-11-05`. |
| `type` | `expense`, `income` or `transfer`. |
| `amount` | A positive number with up to two decimals, like `45.5`. The type says which way the money moves. |
| `description` | Text, or `null`. |
| `category` | A category name, or `null` for Uncategorized. Only expenses have one. A name that doesn't exist yet becomes a new category. |
| `from_account` | The account the money leaves, for an expense or a transfer. It has to be an existing account's name. |
| `to_account` | The account the money enters, for income or a transfer. |
| `note` | Text, or `null`. |
| `changes_balances` | `false` for a transaction recorded without an account. |
| `hidden_from_insights` | `true` to leave an expense or income out of the Insights charts. |
| `posted_on` | The day the bank posted it, like `2026-11-06`, or `null`. |
| `one_off` | `true` for a one-off purchase. Only expenses can be one. |
| `refund_of` | For a refund, the `id` of the purchase it refunds, or `null`. Only income can be a refund, and the purchase has to be an expense in your ledger. |
| `original_amount` | For a charge in another currency, the amount in that currency, like `48.62`, or `null`. Give it together with `original_currency`. |
| `original_currency` | A three-letter currency code like `USD`, or `null`. |
| `source` | Where the transaction came from: `manual`, `import`, `statement`, `store` or `receipt`. New entries default to `import`. |
| `external_ref` | Up to 120 characters that identify it where it came from, such as an order number, or `null`. A new entry with the same `source` and `external_ref` as a transaction in your ledger is flagged as probably already imported. |

Account and category names are matched without regard to capitalization. The `accounts` and `categories` lists at the top of an export are there to copy names from, and importing ignores them. Balance adjustments can be deleted in the app but not edited, so an import refuses changes to them. A file can hold up to 10,000 transactions.

## Purchases

Run these two migrations once on an existing database, in this order, after 006 and before you deploy this version. Transactions and Purchases show errors until both have run.

```sh
mysql -u finance_app -p finance_tracker < api/database/migrations/007_purchases.sql
mysql -u finance_app -p finance_tracker < api/database/migrations/008_purchase_payments.sql
```

As with 006, if your database has a different name, run each file without its first line, `USE finance_tracker;`.

The **Purchases** page keeps what you bought: each store order or receipt, its items, and the charges in your ledger that paid for it. A purchase never adds money on its own. The charge that paid for it already counts that money; the purchase says what it bought.

- **Finding a purchase.** Search by item, store, order number, seller, note or product code. Every word has to appear, and accents and capitals don’t matter. Filter by store, year, status, and whether a charge is linked. **By store and year** shows what each store cost each year after refunds (a cancelled order costs nothing); choose an amount to list those purchases, and choose it again to go back.
- **Charges.** Open a purchase to see its items, the order’s details and the charges that paid for it. **Link a charge** lists expenses from 10 days before the order to 10 days after it that still have money not linked to another purchase, the same amount first. One charge can pay for several orders, and one order can take several charges, but a charge’s links never add up to more than the charge. In Transactions, a linked charge is marked with its store, like **Amazon purchase**, and its shopping-bag button, or **View purchase** in its edit window, opens the purchase.
- **Deleting.** **Delete purchase** removes the purchase, its items and its links. The charges stay in your ledger, except a history entry that a purchases import added for an order older than your statements: that one goes too, unless another purchase or a refund uses it.

### Adding and changing a purchase by hand

For a receipt or an order that isn’t in a purchases file, select **Add** on the Purchases page. Enter the store, the day, whether you bought it online or in a store, and each item: what it was, how many, what they cost together and its status. The total is the items, plus shipping, less the discount; type over it when the receipt says otherwise. A store you’ve bought from before brings the way you usually buy there. Fluent warns you when that store already has a purchase with the same order number, or one on the same day for the same total.

- **Paid by.** Choose the expense that paid for it from the ones within 10 days of its date that still have money not linked to a purchase, the same amount first, or link one later. To start from the charge instead, open an expense in Transactions and select **Add the purchase**: the store, the day and the amount come from the expense, and the purchase is linked to it. A link takes what the expense has left, up to the purchase’s total.
- **Receipt.** Add the receipt, the invoice or a photo of it before you save, and it’s kept with the purchase. Each file can be up to 10 MB.
- **Changing it.** Open the purchase and select **Edit purchase**. Its charges, receipts and who each item was for stay as they are. Taking out an item that was bought for someone or has photos deletes those too, after you confirm. An item can’t cost less than the shares others owe for it, and the total can’t be less than the charges linked to it: unlink one first. For an old order whose history entry came from a purchases import, the entry follows the order’s new total and day, and goes when the order is refunded in full.
- **Order numbers.** Two purchases from the same store can’t share an order number, whatever the capitals.

### Importing purchases

Select **Import** on the Purchases page and choose a purchases file. As with transactions, Fluent checks the whole file first and lists the purchases it would add and the charges it would link, and nothing is saved until you select **Import** in that list. If any entry has a problem, nothing is imported. A charge Fluent can’t find is only a warning: its purchase still comes in without it, and you can link the charge later on the Purchases page. Everything is saved together, and if your purchases or transactions change between the check and the import, Fluent checks the file again instead of saving.

```json
{
  "format": "fluent-purchases",
  "version": 1,
  "currency": "MXN",
  "purchases": [
    {
      "store": "Amazon",
      "order_ref": "123-4567890-1234567",
      "date": "2025-03-14",
      "total": 899,
      "items": [{ "name": "USB-C cable", "quantity": 2, "unit_price": 449.5, "total": 899 }],
      "payments": [{ "date": "2025-03-14", "charge": 899, "amount": 899, "description": "AMAZON MX" }]
    }
  ]
}
```

- **Purchases already in Fluent.** An entry with the same store and order number as a purchase in Fluent is that purchase. A receipt without an order number matches on store, channel, day and total. Store names and order numbers are compared without regard to capitals or accents. A purchase that’s already in Fluent stays as it is. If it has no charge linked yet, the import adds the links the file can make now, so you can import a store file before the statements that hold its charges and again after. Its items that don’t name anyone yet get the file’s `shares` (see **People and paybacks**).
- **Payments.** Each entry in `payments` links one expense. Name it by its id with `transaction`, or by the `date` and `charge` your statement shows. Fluent then links an expense from that day for that amount that still has `amount` not linked to other purchases. If several match, it takes the one added first, preferring one whose description is `description` (capitals and accents aside).
- **Orders older than your statements.** For an order with no charge in your ledger, `history_charge` adds an expense that doesn’t change balances (see **Transactions that don’t change balances**), so Insights still counts it. The expense is dated the day of the order, for its total less `refunded`, with `source` set to `store` and the order number as `external_ref`, and it’s linked to the purchase. A history entry just like it that isn’t linked to anything yet is linked instead of added again.

| Purchase field | Value |
| --- | --- |
| `store` | The store’s name, like `Amazon`. Required. |
| `channel` | `online` (the default) or `in_store`. |
| `order_ref` | The order number at that store, or `null`. |
| `seller` | Who sold it, for a marketplace order, or `null`. |
| `date` | The day of the order, like `2026-11-05`. Required. |
| `status` | `completed` (the default), `pending`, `cancelled`, `returned` or `refunded`. |
| `total` | What the order cost, like `899` or `45.5`. Required. |
| `shipping`, `tax`, `discount` | Parts of the total, or `null`. |
| `refunded` | How much the store gave back, up to the total, or `null`. |
| `original_total`, `original_currency` | For an order in another currency, its total in that currency and a three-letter code like `USD`. Give both or neither. |
| `card_ending` | The last four digits of the card that paid, like `"1234"`, or `null`. |
| `note` | Up to 500 characters, or `null`. |
| `items` | A list of what was bought, with at least one item. Required. |
| `payments` | A list of the charges that paid for it, or `null`. |
| `history_charge` | `{ "category": "Electronics", "description": "Amazon" }` to add a history entry for an order your statements don’t cover, or `null`. A category that doesn’t exist yet is created, and `description` defaults to the store. Only for a purchase without `payments` that cost something after refunds. |

| Item field | Value |
| --- | --- |
| `name` | What it is. Required. |
| `variant` | A size, color or model, or `null`. |
| `quantity` | How many, with up to three decimals. Defaults to 1. |
| `unit_price` | The price of one, or `null`. |
| `total` | What this line cost. Required. |
| `list_price` | The price before discounts, or `null`. |
| `status` | `delivered` (the default), `pending`, `cancelled`, `returned` or `refunded`. |
| `product_ref` | The store’s code for the product, like an ASIN, or `null`. |
| `url` | The product’s page, starting with `https://`, or `null`. |
| `shares` | Who you bought it for and what they paid back, or `null`. See **People and paybacks**. |

| Payment field | Value |
| --- | --- |
| `transaction` | The id of an expense in your ledger. Use this or `date`, not both. |
| `date` | The day of the charge, as your ledger has it. |
| `charge` | With `date`: the charge’s amount. Defaults to `amount`. |
| `amount` | How much of the charge paid for this purchase. With `transaction`, it defaults to everything the charge has left; with `date`, give `amount` or `charge`. |
| `description` | With `date`: the charge’s description, to choose between charges of the same day and amount. |

A bare list of purchases works too. A file with `currency` has to be in your ledger’s currency. A file can hold up to 5,000 purchases, each with up to 500 items.

## People and paybacks

Run this migration once on an existing database, after 006, 007 and 008 and before you deploy this version. Transactions, Purchases and Insights show errors until it has run.

```sh
mysql -u finance_app -p finance_tracker < api/database/migrations/009_people_and_paybacks.sql
```

As with 006, if your database has a different name, run the file without its first line, `USE finance_tracker;`.

When you buy something for someone else, open the purchase and select **Bought it for someone else?** under the item. Choose who it was for and enter their share of what it cost, or 0 for a gift. An item can be for several people, one share each, but its shares can’t add up to more than it cost.

- **Paybacks.** When they pay you back, enter it in **Paid back**, choose who paid if it wasn’t them, and choose the income it came in as. Fluent lists income from 30 days before the order to 120 days after it that still has money other paybacks haven’t used, the ones for exactly what was paid back first, then those closest to the order date. Choose **Cash, or money outside your accounts** if it never reached an account in Fluent.
- **How paybacks count.** A payback lowers what its purchase cost, the way a refund does. Each charge linked to the purchase costs less by its part of the payback, in Transactions, the Overview and Insights, and a charge that was refunded and paid back too never costs less than nothing. The part of an income that brought a payback doesn’t count as income. A payback on a purchase with no charge linked has nothing to lower until you link one. The Purchases page still shows each purchase’s whole price, and a purchase’s details show **Your part** and what was paid back.
- **In the ledger.** A charge shows how much of it was paid back, like **$400.00 paid back**. An income that brought a payback is marked **Payback**, with who it came from, and its shopping-bag button opens the purchase. That income can’t become an expense or a refund, or go below what it brought. If you delete it, the payback stays, counted as cash or money outside your accounts.
- **Owed to you.** This tab on the Purchases page lists everyone you’ve bought for: their share, what they still owe, and what they’ve paid you back, whoever it was for. Choose someone to see only their items. **Still owed** lists what hasn’t been paid back yet, the oldest first, with **Mark as paid**, and **Paid back** lists what has. Rename people there, and remove someone who isn’t on any purchase. On the **Orders** tab, **Bought for** shows the purchases for one person, or only what you bought for yourself.

In a purchases file, an item’s `shares` says who it was for:

```json
"items": [{ "name": "Blender", "total": 1200, "shares": [{ "person": "Mom", "amount": 1200, "paid_back": 1200 }] }]
```

| Share field | Value |
| --- | --- |
| `person` | Who it was for, up to 60 characters. Required. Someone who isn’t on your list yet is added. |
| `amount` | Their share of what the item cost, or `0` for a gift. Required. An item’s shares can’t add up to more than its `total`. |
| `paid_back` | How much of their share they’ve paid back, up to `amount`, or `null` for nothing yet. |
| `paid_by` | Who paid it back, if it wasn’t them, or `null` when no one was named. Leave it out when they paid it themselves. |
| `note` | Up to 255 characters, or `null`. |

A payback from a file counts as cash or money outside your accounts. To tie it to the income it came in as, select it on the purchase or in **Paid back** and choose that income. Importing a file again adds its shares to purchases already in Fluent, but only to items that don’t name anyone yet, and only when the item at that place in the order has the same name.

## Receipts, statements and photos

Run this migration once on an existing database, after 009 and before you deploy this version. Purchases, Transactions and Accounts show errors until it has run.

```sh
mysql -u finance_app -p finance_tracker < api/database/migrations/010_attachments.sql
```

As with 006, if your database has a different name, run the file without its first line, `USE finance_tracker;`.

Fluent keeps the files on your server, outside the public website, and sends them only to you once you’re signed in. Choose the folder in `api/.env`:

```env
FILES_DIR=/home/your-user/fluent-files
```

Without `FILES_DIR`, Fluent uses a `fluent-files` folder beside the website’s own folder (for example beside `public_html`), and creates it. It refuses a folder inside the website, where anyone could download the files. Each file is saved once, however many places it goes, with a small preview of each photo made the first time a page shows it (that needs PHP’s GD extension; without it, pages load the whole photo). Back up this folder along with the database, which keeps only each file’s name and fingerprint.

- **Attaching.** Open a purchase and select **Add a receipt or invoice** under **Receipts and files**, or open a transaction and select **Attach a receipt** under **Receipts and statements**. On the Accounts page, **Statements** keeps each statement’s PDF: choose **Attach its PDF** when you add a statement, or the paperclip beside one already in the list. A file can be a JPEG, PNG, WebP, GIF, HEIC or PDF of up to 10 MB. If the server turns a file away as too large, raise `upload_max_filesize` and `post_max_size` in its PHP settings (on Hostinger, **PHP Configuration** in hPanel).
- **Seeing them.** A photo shows its preview, and any file opens in a new tab. The Purchases list shows each purchase’s product photo, or its receipt when it has no photo, and a purchase shows each item’s photo beside it. A transaction shows its own files, the receipts of the purchases it paid for, and the statement that covers its day; a history entry isn’t in an account, so it shows every statement that covers its day.
- **Deleting.** The trash button on a file deletes it after you confirm. Deleting a purchase, transaction or statement deletes its files too, and a file leaves the server once nothing uses it.

### Attaching a folder

To attach many files at once, put them in a folder with an `attachments.json` that says where each one goes, select **Files** on the Purchases page and choose the folder. Your browser reads the files, and Fluent checks the whole list and shows how many files it would attach and send and the statements it would add. Nothing is saved until you select **Attach** in that window, and if any entry has a problem, nothing is attached. The browser then sends the files, so keep the page open until it finishes. A file already attached to its place is skipped, and a file Fluent already keeps is linked without being sent again, so you can attach the same folder again after adding to it, or to retry files that didn’t make it. Browsers read files this way only on a secure page: open Fluent over `https`, or on `localhost`.

```json
{
  "format": "fluent-attachments",
  "version": 1,
  "attachments": [
    { "file": "receipts/0001.jpg", "purchase": { "store": "Corner Market", "date": "2025-03-14", "total": 245.5 } },
    { "file": "photos/cable.jpg", "purchase": { "store": "Amazon", "order_ref": "123-4567890-1234567" }, "item": { "position": 1 } },
    { "file": "receipts/0002.jpg", "transaction": { "date": "2025-03-20", "amount": 120 } },
    { "file": "statements/2025-03.pdf", "statement": { "account": "Everyday Debit", "period_start": "2025-03-01", "period_end": "2025-03-31", "opening": 10250, "closing": 9875.4 } }
  ]
}
```

| Attachment field | Value |
| --- | --- |
| `file` | The file’s path inside the folder, like `receipts/0001.jpg`. Required. |
| `purchase` | The purchase it goes with, by `store` and `order_ref`, or for a purchase without an order number by `store`, `date` and `total`, with `channel` (`online` or `in_store`) to choose between two. The purchase has to be in Fluent already, so import it first. |
| `item` | With `purchase`: the items it goes with instead of the whole purchase, by `position` (counting from 1), `product_ref` or `name`. Every item that matches gets it. |
| `transaction` | A transaction’s id, or its `date` and `amount`, with `type` (`expense`, `income` or `transfer`) and `description` to choose between transactions of the same day and amount. |
| `statement` | The statement it goes with, by `account` (its name on the Accounts page) and `period_end`, the day it closed. If Fluent doesn’t have that statement yet, it’s added with `closing`, and `period_start` and `opening` when you give them. For a credit card, give what you owed as a negative amount, the way Fluent keeps a card’s balance. |
| `kind` | `receipt`, `statement`, `photo`, `invoice` or `other`. Defaults to `photo` for an item, `statement` for a statement and `receipt` for the rest. |
| `note` | Up to 255 characters, or `null`. |

Each entry goes with one `purchase`, `transaction` or `statement`. A bare list of entries works too. A list can hold up to 5,000 entries, and the same file can appear in several of them.

## Statement check and rules

Run this migration once on an existing database, after 010 and before you deploy this version. Every list of accounts now includes its cards, so most pages show errors until it has run.

```sh
mysql -u finance_app -p finance_tracker < api/database/migrations/011_rules_and_cards.sql
```

As with 006, if your database has a different name, run the file without its first line, `USE finance_tracker;`.

### Rules

A rule says what a bank line means when its text contains some words: what to call it, its category, or the other account when the money moved between two of yours. Select **Rules** on the Accounts page to add, change, delete or search them. The text to look for needs at least three letters or digits, and case and accents don’t matter. When several rules fit a line, the one with the longest text wins, then one made for the line’s account (**For lines of**), then the oldest. Rules name the lines Check statements adds; they don’t change transactions you already have.

### Cards

Edit an account to list the cards that spend from it: the last four digits, a name, and optionally the days the card was in use. When a store order was paid with one of these cards, its charge picker on the Purchases page suggests that account’s charges first.

### Importing rules and cards

Select **Rules**, then **Import**, and choose a rules file. You see every rule and card it would add first, and nothing is saved until you select **Import** in that window. If any entry has a problem, nothing is added. A rule for text Fluent already has a rule for, or a card it already has, is skipped, so importing the same file again adds nothing. A category the file names that Fluent doesn’t have is added.

```json
{
  "format": "fluent-rules",
  "version": 1,
  "rules": [
    { "contains": "CORNER MARKET", "merchant": "Corner Market", "category": "Food & Groceries" },
    { "contains": "TRANSFER TO SAVINGS", "transfer": "Everyday Savings", "account": "Everyday Debit" },
    { "contains": "MONTHLY FEE", "merchant": "Bank fee", "category": "Bank Fees" }
  ],
  "cards": [
    { "account": "Everyday Debit", "last4": "1234", "label": "Debit card", "from": "2024-05-01", "until": null }
  ]
}
```

| Field | Value |
| --- | --- |
| `contains` | The text to look for in a line’s description and the shop the statement names, up to 120 characters. Required. |
| `merchant` | What to call the transaction, up to 120 characters, or `null` to keep the bank’s name for it. |
| `category` | A category’s name, for spending. Leave it out for a transfer. |
| `transfer` | The other account’s name, when the money moves between two of your accounts. |
| `account` | The account the rule is for, or `null` for every account. |
| `last4` | A card’s last four digits, as text like `"1234"`, with the `account` it spends from. |
| `label`, `from`, `until` | The card’s name, and the first and last days it was used, like `2024-05-01`, or `null`. |

A file can hold up to 2,000 rules and 2,000 cards.

### Checking statements

Select **Check statements** on the Accounts page and choose one or more statement files, several months at once if you like. Fluent checks every line and shows the result first. Nothing is saved until you select **Import**.

- **Matched.** A line matches a transaction in the same account with the same amount, up to 5 days apart, since banks post some transfers days late. Several transactions of one day can add up to one line (things you entered one by one), and several lines of one day can add up to one transaction (a fee and its tax). A history entry matches too, and joins the account when you import. Choose **Not this** when a match is wrong, and the files are checked again.
- **New.** A line Fluent doesn’t have becomes a transaction, named by your rules, and you untick the ones to leave out. When both sides of a move between your accounts are in the files, they become one transfer. A line a few cents from something only Fluent has, a few days apart, is pointed out, since one of the two may have a typo.
- **Before Fluent tracked the account.** Lines from before an account’s first transaction in Fluent are history, so they aren’t added. Money moved to or from an account before its first transaction goes in the statement’s account alone, so the other account’s balances stay as they are.
- **Balance adjustments.** When you update a balance, Fluent records the difference as an adjustment that holds the balance you set at the end of that day. Lines imported on or before that day change the adjustment instead of every balance after it, and an adjustment the lines explain completely is removed. The window lists each adjustment that changes. What’s left in one is what Fluent still doesn’t explain.
- **Closing balances.** Each statement shows the bank’s closing balance next to Fluent’s, now and after importing, and is kept for the Statements window. Checking a statement again changes nothing that was already imported.

A statement file lists one or more statements:

```json
{
  "format": "fluent-statement",
  "version": 1,
  "source_file": "Everyday 2025-03.pdf",
  "statements": [
    { "account": "Everyday Debit", "bank": "Example Bank", "period_start": "2025-03-01", "period_end": "2025-03-31", "opening": 10250, "closing": 9875.4, "lines": [
      { "date": "2025-03-04", "purchase_date": "2025-03-03", "description": "CORNER MARKET 0042", "merchant": "Corner Market", "amount": -374.6, "balance": 9875.4 }
    ] }
  ]
}
```

| Statement field | Value |
| --- | --- |
| `account` | The account’s name on the Accounts page. Required. |
| `period_end`, `closing` | The day the statement closed and its closing balance. Required. For a credit card, give what you owed as a negative amount. |
| `period_start`, `opening` | The first day it covers and its opening balance, or `null`. |
| `bank` | The bank’s name, up to 40 characters. New transactions note it. |
| `lines` | The statement’s lines, or `null` for a statement that gives only its balances. |
| `file` | The PDF the statement came from. Defaults to the file’s `source_file`, or the file’s own name. |

| Line field | Value |
| --- | --- |
| `date` | The day the bank posted the line. Required. |
| `amount` | What the line added to the balance, negative for money out, with up to two decimals. Required. |
| `description` | The line’s text, up to 500 characters. Required. |
| `purchase_date` | The day of the purchase, when the bank shows it apart from `date`, or `null`. |
| `merchant` | The shop or the other side of the transfer, up to 120 characters, or `null`. |
| `balance` | The balance after the line, or `null`. |

One check takes up to 200 statements and 20,000 lines. Two statements of one account can’t cover the same days.

## Test credit-card dates

```sh
php api/tests/BillingCycleTest.php
```

## Test the exports and imports

```sh
npm test
php api/tests/TransactionImportTest.php
php api/tests/PurchaseImportTest.php
php api/tests/PurchaseFormTest.php
php api/tests/AttachmentsTest.php
php api/tests/AttachmentImportTest.php
php api/tests/RulesTest.php
php api/tests/StatementCheckTest.php
```
