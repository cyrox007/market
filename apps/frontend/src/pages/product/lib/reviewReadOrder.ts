// Client-side request order shared by product snapshots and review pages.
// Keep it on the cached response: revisiting a cached page or a delayed
// earlier request must not replace a count from a newer request.
let nextOrder = 0;

export function nextReviewReadOrder(): number {
  return ++nextOrder;
}
