import { describe, expect, it } from "vitest";
import { proposeRevision, approveRevision } from "./agent-knowledge-lifecycle";

const input = { id: "norm-1", title: "Montagenorm", content: "2 uur per element", source: "Reviewed measurement" };
describe("knowledge lifecycle", () => {
  it("creates a draft with provenance", () => {
    expect(proposeRevision(input, "7")).toMatchObject({ revision: 1, status: "draft", authoredBy: "7", source: input.source });
  });
  it("rejects missing provenance", () => {
    expect(() => proposeRevision({ ...input, source: "" }, "7")).toThrow();
  });
  it("blocks self approval", () => {
    expect(() => approveRevision(proposeRevision(input, "7"), "7", "2026-12-07T12:00:00Z")).toThrow();
  });
  it("records independent approval", () => {
    expect(approveRevision(proposeRevision(input, "7"), "8", "2026-12-07T12:00:00Z")).toMatchObject({ status: "approved", approvedBy: "8" });
  });
  it("creates a new draft without carrying approval forward", () => {
    const previous = approveRevision(proposeRevision(input, "7"), "8", "2026-12-07T12:00:00Z");
    const next = proposeRevision({ ...input, content: "3 uur per element" }, "7", previous);
    expect(next.revision).toBe(2);
    expect(next.status).toBe("draft");
    expect(next.approvedBy).toBeUndefined();
    expect(previous.content).toBe(input.content);
  });
  it("rejects repeated approval", () => {
    const previous = approveRevision(proposeRevision(input, "7"), "8", "2026-12-07T12:00:00Z");
    expect(() => approveRevision(previous, "9", "2026-12-07T12:00:00Z")).toThrow();
  });
});
