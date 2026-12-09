STRUCTURED OUTPUT:

This run takes the report as structured output: return the report object as your structured output and write no report file; the step writes it from what you return. Where the instructions above say to write `ai-review.json`, this replaces that. Where they say to print the review as your final reply, print it first: the report is the last thing you answer.

Where the instructions above say to stop with the skipped report, return that object: `{"skipped": true, "summary": "<why, in one line>", "result": "PASSED", "findings": []}`. Nothing is published for it.
