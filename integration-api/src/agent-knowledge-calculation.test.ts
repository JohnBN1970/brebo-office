import { describe, expect, it } from "vitest";
import {
  calculationProposalsSchema
} from "./agent-calculation-proposals";

const proposal = {
  line_id: "line-001",
  field: "quantity",
  proposed_value: "144.0000",
  reason: "24 kozijnen maal 6 meter",
  source: "Berekening ter beoordeling"
};

describe("Structured calculation proposals", () => {
  it("accepts valid proposals", () => {
    expect(
      calculationProposalsSchema.safeParse([proposal]).success
    ).toBe(true);
  });

  it("accepts no proposals", () => {
    expect(
      calculationProposalsSchema.safeParse([]).success
    ).toBe(true);
  });

  it("rejects duplicate proposals", () => {
    expect(
      calculationProposalsSchema.safeParse([
        proposal, proposal
      ]).success
    ).toBe(false);
  });

  it.each([
    { field: "delete" },
    { proposed_value: "-1" },
    { proposed_value: "0" },
    { proposed_value: "1000000" },
    { proposed_value: "1.12345" },
    { line_id: "../invalid" },
    { source: "" },
    { reason: "" },
    { execute: true }
  ])("rejects invalid proposal %j", change => {
    expect(
      calculationProposalsSchema.safeParse([
        { ...proposal, ...change }
      ]).success
    ).toBe(false);
  });

  it("rejects oversized batches", () => {
    expect(
      calculationProposalsSchema.safeParse(
        Array.from({ length: 21 }, (_, i) => ({
          ...proposal,
          line_id: "line-" + i
        }))
      ).success
    ).toBe(false);
  });
});
