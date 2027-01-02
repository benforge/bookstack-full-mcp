// Reads the JSON files of the demonstration scripts. The message of an error
// gives only the file and the reason, never a part of the file: the message of
// JSON.parse can show it, for example a password.
import { readFileSync } from 'node:fs'

// An error whose message has no part of the file: the scripts print it.
export class JsonFileError extends Error {}

// The JSON value of the file. The kind names the file in an error, for example
// "scenario file".
export function readJsonFile(path, kind) {
    let text
    try {
        text = readFileSync(path, 'utf8')
    } catch (error) {
        throw new JsonFileError(`the ${kind} ${path} cannot be read (${error?.code ?? 'error'})`)
    }
    try {
        return JSON.parse(text)
    } catch {
        throw new JsonFileError(`the ${kind} ${path} is not valid JSON`)
    }
}
