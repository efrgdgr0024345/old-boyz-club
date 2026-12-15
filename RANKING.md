# Board network scoring, version 2

Open **Board network** from the cards, or use `?network=1&person=michelle-hinchliffe`. Choose a person, adjust the weights and press **Apply settings**. Bookmark the resulting URL to preserve the assumptions. **Reset** restores the defaults. A later data refresh may change results for the same URL.

## Evidence and identity

The release snapshot contains company and person IDs, roles, appointment dates, report years, source links and page numbers for historical records. The 13 Macquarie Bank records were transcribed from [pages 28–34 of the 2024 report](https://raw.githubusercontent.com/NatDy96/RAG/86da1772dc0a01ebc092b4e70a29f2dc541f85ca/data/reports/mqg_2024.pdf#page=28) using Bank appointments, separate from Macquarie Group appointments. This third-party PDF has SHA-256 `2698791fda1f401dfa42bce58b2e27a39def331313a6f28960c819f370c72e47`. The Macquarie records supplement the network only.

Keep IDs stable across reports. Assign the same person ID across companies only after identity review. The BHP and Macquarie Bank biographies on PDF pages 103 and 32 corroborate Michelle Hinchliffe's service on both boards. Unreviewed live names are keyed by issuer and name and may split a person's history. The two live issuer pages provide snapshots only. The refresh replaces the last saved view, so it cannot reconstruct historical departures.

The directory uses [the SQLite catalogue](RESEARCH.md). It groups people with identical roster sets, counts distinct shared companies between groups, and subtracts each recipient’s self-contribution. Individual service histories and mass remain separate. Default scores are indexed when the evidence changes. A custom scenario uses temporary tables. Directory filters and page boundaries do not restrict the population. Explicit non-board relationships do not affect the model.

The reference implementation, retained for regression checks and the separate pilot, builds four in-memory indexes.

- People → appointments and distinct company IDs by calendar year
- Companies → member IDs
- Company and dated roster → member IDs observed together
- Person pair → distinct companies where both appeared on the same roster

Board seats include chairs and executive directors. Secretary-only roles are excluded. A source reporting continuous service contributes every calendar year from appointment through observation, including partial years. Unknown starts contribute only the observation year. Gaps remain gaps. No appointment is projected into future years.

## Director to CEO

Enter the CEO start in `ceo_appointed` on a sourced appointment row for the **same company and person**. Check both dates against the source. Use month and year or day, month and year. The earliest possible CEO date must follow the latest possible director start and fall within the observed service years. A title alone, simultaneous starts, overlapping date uncertainty and missing dates earn no credit.

The CEO bonus enters the service total before PageRank. It is the company multiplier times the chosen percentage, credited once per person and issuer in the transition year. Repeated reports and later CEO years earn no additional bonus. Set the percentage to zero to disable its score effect.

[Page 29](https://raw.githubusercontent.com/NatDy96/RAG/86da1772dc0a01ebc092b4e70a29f2dc541f85ca/data/reports/mqg_2024.pdf#page=29) records Shemara Wikramanayake as a Macquarie Group director from August 2018 and CEO from December 2018. The Group sample includes only eight directors whose Bank biographies explicitly confirm Group seats. It is a partial roster. The Group CEO appointment earns no bonus at the Bank.

## Age evidence

Each sourced appointment record can carry an `age_observations` list. The person's stable ID, company, URL and page come from the parent record. Preserve observations separately across reports. A report age describes the report year, even if the appointment happened much earlier. The pinned CBA extractor reads nine explicit age fields on PDF pages 47 and 48.

An illustrative event record could read as follows.

```json
{"event":"ceo_appointment","age":21,"year":2020,"quote":"appointed CEO at age 21"}
```

Allowed events are `report`, `board_appointment` and `ceo_appointment`. Only attach a narrative claim after confirming who it describes and what event the age refers to. Use a null year for undated claims. Given age A in year Y, the birth year could be Y − A − 1 or Y − A. No precise birth date or education history is inferred. Age never enters the scoring calculation.

## Model and defaults

| Setting | Default | Effect |
| --- | --- | --- |
| Company multiplier | 1× each | Each company has a manual 0.25–5× weight. These are scenario assumptions, independent of director count. |
| Tenure bonus | 10% | Add 10% of base weight per prior consecutive year at that company, capped at nine increments. |
| Network share | 35% | Fraction redistributed through observed peers at each iteration. Set to zero to use service alone. |
| CEO transition | 50% | Add 0–200% of one base company-year once for a documented director-to-CEO move at that company. |
| Repeat ties | 100% | Each additional shared company adds one unit of edge weight. This only affects relative shares among a person's peers. |

For example, three years at 4× yield 4 + 4.4 + 4.8 = 13.2 service points. Three single-year appointments at 1× yield 3 points. Role changes within a company-year never double count. Concurrent seats at different companies count separately.

Normalize each person's total service points by the population total to get the restart distribution p. Construct a weighted random walk P by dividing each peer link weight by the sum of that person's link weights. Isolated nodes send their share to p. Starting from p, repeat the personalized PageRank update with network share d.

    next = (1 − d) p + d Pᵀ current

Stop when the sum of absolute differences is below 1e-11 or after 200 steps. The 85% maximum keeps the process convergent. The service component includes the restart and any isolated-node redistribution. The network component is incoming peer mass. Scale both by 100 divided by the leading mass. Round scores to one decimal and assign tied scores the same rank. Filtering companies preserves this global ranking.

These are relative model scores. Incomplete records, especially snapshot-only observations, can substantially lower scores. A rise in rank can coincide with a lower score if the leader gains more. The model pools historical and recent evidence and cannot establish current authority, family relationships or favouritism. The Macquarie Bank and Group boards are related entities. Their overlapping memberships contribute to both service and repeat ties, so high scores may reflect group structure.

Run `php test-network.php` for scoring checks and `python3 test-loader.py` for the installed interface.

## Reading a person's contributions

Expand **Network contributions** to see both directions of the final update. For a link from i to j, the displayed contribution is the damping factor times i’s previous probability times the fraction of i’s outgoing link weight going to j, scaled by the same factor as the scores. Network mass can travel through multiple colleagues and return to the original person. The 85% preset uses conventional PageRank damping with our service-based restart distribution. The prior and edge weights make this personalized PageRank.
