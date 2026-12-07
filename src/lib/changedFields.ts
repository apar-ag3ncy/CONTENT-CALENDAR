/** Send only fields changed in this form, preserving unrelated edits by colleagues. */
export function changedFields<T extends object>(original: T, next: Partial<T>): Partial<T> {
  return Object.fromEntries(
    Object.entries(next).filter(([key, value]) =>
      JSON.stringify(value) !== JSON.stringify(original[key as keyof T])),
  ) as Partial<T>
}
