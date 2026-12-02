# Marketing: Competitive Analysis and Band/Venue Interview Questions

**Status:** Research complete; interviews not started  
**Date:** 2026-12-02  
**Related docs:** `docs/reference/feature_saas_pricing_model.md`, `docs/reference/feature_future_strategy_licensing_communitypro_monetization.md`, `docs/reference/marketing_video.md`

---

## Overview

GigHive was built from features that were useful for the StormPigs jams, not from a market check. This doc records where GigHive stands against current tools, and the interview questions to ask bands and venues before more SaaS work.

Prices and features were checked on each vendor's site on 2026-12-02. They change often, so re-verify them before relying on them.

---

## Competitor Scan (2026-12-02)

| Tool | Type | Guests upload without app/account | Video | Moderation | Price |
|---|---|---|---|---|---|
| POV | Event QR camera | Yes (App Clip/Instant App) | Not confirmed (photo-first) | Not confirmed | Free ≤10 guests; $14.99 (50), $34.99 (100), $89.99 (250) per event; business add-on +$15–30. Has Concerts and Bars & Clubs use-case pages |
| Kululu | Event QR album | Yes | Yes | Yes (Pro) | Free / Plus / Pro; prices load only at checkout, so not captured |
| GuestPix | Event QR gallery | Yes | Yes | Yes (business plans) | Wedding $49 / $89 / $119; business $49 / $97 / $197, one-time; claims 200k+ events |
| Wedibox | Wedding QR gallery | Yes | Yes | Not confirmed | Free (50 uploads); $29 / $49 / $79 one-time, with 1–2 years of storage |
| iCloud Shared Albums | Consumer albums | iOS 27 adds web contributions without an Apple Account or Apple device | Yes | Owner can delete | Free |
| Google Photos | Consumer albums | Link sharing to non-users; contributing without an account not confirmed | Yes | Owner controls | Free 15 GB; Google One 100 GB $1.99/mo, 2 TB $9.99/mo, 5 TB $19.99/mo |
| Immich | Self-hosted library | Yes, public links can allow uploads (expiry, password) | Yes | Owner controls | Free (AGPL); optional $25/$100 supporter license with no paywalled features; ~120.7k GitHub stars |
| Jellyfin | Self-hosted streaming | No guest upload | Yes | n/a | Free; ~60k GitHub stars |
| Vimeo | Video hosting | No | Yes | n/a | $12 / $25 / $75 per seat/month; 2 / 4 / 7 TB storage |
| **GigHive** | Self-hosted + planned SaaS | Yes (iPhone app, or `db/upload_form_single.php` web form) | Yes, video-first, TUS resumable | Yes (approval queue; gallery only for contributors) | Self-host free (AGPL); planned SaaS $20/mo per gallery after 14-day trial, accounts $40 / $99.95 per month; 0 GitHub stars, 0 forks |

Not captured: Joy (photo-sharing page returned 404).

---

## Findings

- **QR upload is table stakes:** every event competitor offers QR upload with no app download. Kululu and GuestPix also sell moderation, so the approval queue is not unique.
- **The free floor is rising:** iOS 27 Shared Albums will accept web contributions without an Apple Account. Immich already offers public upload links to self-hosters.
- **The market prices per event, once:** competitor plans cost $15–$197 one-time. At $20/month, a GigHive gallery costs more than POV's 100-guest plan within 2 months and more than GuestPix Classic within 3. Storage tiers (500 GB / 1 TB / 5 TB) sell the commodity part.
- **The concert niche is not empty:** POV markets to concerts, bars and clubs, though as a photo-first "disposable camera."
- **Self-hosted library, streaming and AI tagging are commoditized:** Immich and Jellyfin are free and have large communities.
- **No outside adoption signal yet:** the public repo has 0 stars and 0 forks.

---

## Where GigHive Is Different

- **Music-native structure:** sessions, songs, setlists, per-song cuts, and multi-angle clips under one event. None of the scanned tools models songs or setlists.
- **Long-form video:** competitors are photo-first. Long concert video is where hosted storage costs hurt, and self-hosting is cheap.
- **Ownership:** self-hosting plus AGPL appeals to bands, venues, and organizers who care about owning their data.

Candidate positioning: *the multi-angle archive of every gig, built from fan phones, organized by song.* The buyers would be bands, small venues, and promoters, not wedding couples.

---

## Recommendation

1. Pause generic SaaS work (OIDC federation, billing enforcement, storage tiers) until there is evidence of demand.
2. Treat the web upload form as the primary guest path and the iPhone app as optional.
3. Test per-show pricing (about $20–50 one-time) or a small band subscription instead of monthly per-gallery tiers.
4. Interview 5 bands or venues (questions below). Run QR galleries at real gigs with anyone who agrees.
5. If that doesn't land, GigHive remains valuable as the StormPigs archive and as a portfolio project.

---

## Interview Questions

Ask about past behavior, not hypothetical wants. Do not mention GigHive until the closing questions.

### Core (bands and venues)

1. "Tell me about the last gig where someone filmed you. What happened to that footage?"
2. "How do you collect fan or crowd video today? Do you ask for it, search Instagram tags, or not bother?"
3. "Have you ever gone looking for a specific song from a specific show? How did that go?"
4. "Have you paid for anything to capture or keep gig footage, like a videographer, an app, or storage? What did it cost?"
5. "What's the most annoying part of dealing with gig video right now?"

### Bands only

6. "What do you do with recordings of your shows or rehearsals? Do you review them, post them, or archive them?"
7. "Who in the band handles video, and how much time does it take?"

### Venues only

6. "Do you use crowd footage for promotion? Where does it come from?"
7. "Has a band ever asked you for video from their show?"

### Closing (show GigHive now)

8. "If every fan clip from tonight were sorted by song, from every angle, the next morning, what would you do with it?"
9. "Would you put up a QR code at your next show to try it? Free for now."

### Reading the Answers

- **Strong signal:** they have paid for something, spent hours on it, or agree to a QR test at a real show.
- **Weak signal:** "that's cool" or "I'd probably use that." Polite interest does not predict use.
- **Pricing probe:** if question 4 turns up real spending, ask "What would make this worth $30 a show?"
- **Threshold:** two or more of five agreeing to a real-gig test counts as validation to continue.

---

## Process Going Forward

- Before starting any major feature, spend 15 minutes checking who already does it and what they charge.
- Let interview answers set the roadmap ranking in `docs/reference/next_major_changes_20260906.md`.
