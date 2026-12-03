---
journey: dashboard-overview
group: dashboard-account
actor: customer
mode: browser
plugin: wb-listora
priority: high
roles: [subscriber]
covers: [overview-recent-listings, overview-latest-reviews, overview-caught-up, overview-new-member, card-10570425656]
prerequisites:
  - "{owner} with a published listing carrying an unanswered review; {quiet} with a listing and nothing waiting; {newbie} with no listings, reviews, favourites or claims"
estimated_runtime_minutes: 8
viewports: [1440, 820, 390]
themes: [reign, buddyx-pro, one block theme]
---

# The Overview says what is happening, never an empty page

## Steps

### 1. A member with something waiting
- **Action**: as {owner} open the dashboard Overview.
- **Expect**: Next steps, the five tiles, the limit box when a limit applies, then **Your listings** (up to 3, newest first: status, type, rating, expiry, Edit, View for published) and **Latest reviews** (up to 3 approved reviews on their listings, Reply only where unanswered and replies are on). Each has **View all**. **Reply** lands on that review in the Reviews tab with its box open and focused.

### 2. Nothing waiting
- **Action**: as {quiet}.
- **Expect**: "You are all caught up. Nothing is waiting for you." above the tiles. A section with no rows is absent; Latest reviews is absent with Reviews off.

### 3. A new member
- **Action**: as {newbie}.
- **Expect**: one panel "Add your first listing" with **Add Listing**; no tiles, limit box or recent sections. With submission off, or the listing limit used up, the tiles show instead.

### 4. Header
- **Expect**: Add Listing filled, Post a Need outlined (Pro), Browse Needs quiet. No sideways scroll at any viewport.
