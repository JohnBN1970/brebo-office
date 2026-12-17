// Validated PCM WAV: mono, 16 kHz, 16 bit.
export function speechBudgetUnits(audio: Uint8Array): number {
  return Math.ceil((audio.byteLength - 44) / 32000) * 100;
}
