import { describe, expect, it } from "vitest";
import { speechBudgetUnits } from "./speech-budget";

describe("OnSite speech budget", () => {
  it.each([
    [0.2, 100],
    [1, 100],
    [5, 500],
    [10, 1000],
    [15, 1500],
    [30, 3000],
  ])("reserves by duration: %s seconds", (seconds, expected) => {
    const audio = new Uint8Array(44 + seconds * 32000);
    expect(speechBudgetUnits(audio)).toBe(expected);
  });
});
