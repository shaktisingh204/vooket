# Rank benefits: what each rank gives and how it is reached

This note explains, in plain words, the three rank ladders in Vooket: one for
**customers**, one for **delivery partners** and one for **riders** (ride
drivers). Every number below is the suggested starting value. All of them can
be changed at any time in **Admin → Ranks**, and an admin can pin a rank on
one person from their page (with a reason that goes in the audit log).

The suggested values are kept low on purpose. Start small, watch the numbers
in Reports for a few weeks, then raise them if the business can afford it.

---

## 1. Customer ranks

### How a customer moves up

A customer reaches a rank when **both** of these are true:

- **Completed orders + rides**: food and grocery orders that were delivered,
  plus rides that were completed.
- **Total spend**: the money spent on those orders and rides.

The rank is worked out again every time it is needed, so a customer moves up
as soon as they cross the line. Nobody moves down because of time passing.
Cancelled orders do not count.

### What each rank gives

| Rank | Needs (orders + rides, spend) | Member discount | Free delivery | Priority support |
|---|---|---|---|---|
| Bronze | Everyone starts here | None | No | No |
| Silver | 5 and ₹1,000 | 2% off the items, up to ₹20 per order | No | No |
| Gold | 20 and ₹5,000 | 3% off the items, up to ₹40 per order | On orders above ₹499 | No |
| Platinum | 50 and ₹15,000 | 5% off the items, up to ₹60 per order | On orders above ₹299 | Yes |

### How the customer sees it

- **On the bill.** The rank's saving is one separate line called, for
  example, **"Silver member discount"**. It appears in the cart, at checkout,
  on the order page, on the printed bill and on the invoice. The customer
  does not need a code: it is applied by itself.
- **On the rank chart** (app and website, Vooket Gold screen). Each rank shows
  what it gives, for example "✓ 3% off every order (up to ₹40)" and
  "✓ Free delivery above ₹499", followed by any extra lines the admin wrote.
- **Priority support.** When a Platinum customer opens a help ticket it is
  marked **High** priority, so the support team sees it first.

### Rules that keep the bill fair

- **Who pays.** Vooket pays the member discount. The restaurant or store
  still gets its full share, and the delivery partner still gets their full
  earning.
- **Order of the bill lines.** Item total, then delivery charges, then the
  Vooket Gold discount, then the **member discount**, then the coupon.
- **Before or after the coupon.** The member discount follows the same
  setting as Vooket Gold (**Settings → Pricing options → Gold discount
  applies**). "Before coupon" takes the % on the full item total. "After
  coupon" takes it on what is left after the coupon.
- **It never goes below zero.** Once the coupon and the Gold discount are
  taken off, the member discount can only use up what is left of the item
  total.
- **Free delivery happens once.** If Vooket Gold already made delivery free,
  the rank does not make it free again. Free delivery covers the delivery fee,
  the extra distance charge and their GST. It does not cover the weather
  surcharge.
- **The price does not change at checkout.** The order is charged exactly
  what the cart showed. If the rank benefit shrinks between the cart and
  placing the order (for example an admin lowered it), the customer is asked
  to refresh the cart instead of being charged more without warning.
- **It stacks with Vooket Gold.** A Gold member who is also Silver gets both
  lines. Each line has its own cap.

---

## 2. Delivery partner ranks

### How a partner moves up

A partner reaches a rank when **all three** are true:

- **Completed deliveries**: orders they delivered.
- **Rating**: their average rating from customers.
- **On time %**: of the deliveries where pickup and drop were both recorded,
  the share that reached the customer within the on-time window (30 minutes
  after pickup by default; this can be changed on the same screen).

### What each rank gives

| Rank | Needs | Earning bonus | Order priority |
|---|---|---|---|
| Starter | Everyone starts here | None | Normal |
| Pro | 100 deliveries, rating 4.2, 80% on time | +2% on every delivery earning | Offered orders before Starter partners at the same distance |
| Elite | 500 deliveries, rating 4.6, 90% on time | +5% on every delivery earning | First in line at the same distance |

- **Earning bonus.** The % is added on top of the normal delivery earning
  when the order is delivered. It shows in the partner's earning breakdown.
  Vooket pays it; the customer's price does not change.
- **Order priority.** When a new order is offered, partners within the same
  half kilometre of the pickup are sorted by rank, highest first. A partner
  who is clearly nearer still gets the order first, so customers do not wait
  longer.
- The partner sees their rank, their numbers and what they still need for the
  next rank on the **Profile** screen of the partner app.

---

## 3. Rider ranks (ride drivers)

### How a rider moves up

A rider reaches a rank when **all four** are true:

- **Completed rides**: rides they finished.
- **Rating**: their average rating from customers.
- **Acceptance %**: of the ride requests they answered (accepted or
  declined), the share they accepted. A request that timed out, or that
  another rider took first, does not count against them.
- **Cancellation %**: of the rides they accepted, the share they later
  dropped. This must be **at or below** the rank's limit.

### What each rank gives

| Rank | Needs | Earning bonus | Ride priority |
|---|---|---|---|
| Starter | Everyone starts here | None | Normal |
| Pro | 100 rides, rating 4.3, 70% acceptance, at most 10% cancellations | +2% on every ride earning | Ride requests before Starter riders at the same distance |
| Elite | 500 rides, rating 4.6, 85% acceptance, at most 5% cancellations | +4% on every ride earning | First in line at the same distance |

- **Earning bonus.** The % is added on top of the rider's earning (the fare
  minus Vooket's commission) when the ride is completed. It shows in the
  earning record. Vooket pays it; the fare and the commission do not change.
- **Ride priority.** Works the same way as for delivery partners: riders
  within the same half kilometre of the pickup are sorted by rank, highest
  first.
- The rider sees their rank, their numbers and what they still need for the
  next rank on the **Profile** screen of the partner app (when signed in as a
  ride driver).

---

## 4. Where to change things

| What | Where |
|---|---|
| Customer rank thresholds, member discount, cap, free delivery, priority support, benefit lines | Admin → Ranks → Customer ranks |
| Delivery partner thresholds, on-time window, bonus %, priority, benefit lines | Admin → Ranks → Delivery partner ranks |
| Rider thresholds, bonus %, priority, benefit lines | Admin → Ranks → Rider ranks |
| Member discount before or after the coupon | Settings → Pricing options (same setting as Vooket Gold) |
| Pin one customer's rank | Customers → open the customer → Customer level → Change |
| Pin one delivery partner's rank | Delivery partners → open the partner → Partner rank → Change |
| Pin one rider's rank | Riders → open the rider → Rider rank → Change |

Every change to the ranks, and every pinned rank, is written to the audit log
with who did it and when.

## 5. A worked example

A Gold-rank customer orders food worth ₹600 with a ₹50 coupon. Delivery is
₹40 plus ₹2 GST. The setting is "before coupon" and the customer is not a
Vooket Gold member.

| Line | Amount |
|---|---|
| Item total | ₹600 |
| Delivery fee | ₹40 |
| GST on delivery | ₹2 |
| Gold member discount (3% of ₹600 = ₹18, plus free delivery because ₹600 is above ₹499: ₹42) | −₹60 |
| Coupon | −₹50 |
| **To pay** | **₹532** |

The restaurant is paid on ₹600 of food as usual, and the delivery partner
gets their normal earning for the trip. Vooket covers the ₹60.
