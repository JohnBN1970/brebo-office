import { defineConfig } from "vitest/config";

/** Network-free endpoint/provider fixtures; no worker deployment or account credentials. */
export default defineConfig({
  test: {
    environment: "node",
    include: ["test/marketing-proposals.unit.ts"],
    maxWorkers: 1,
    fileParallelism: false,
  },
});
