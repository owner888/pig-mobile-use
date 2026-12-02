# Mobile Use messaging and email tasks

## Scope of authorization

- **Read only:** open only the requested account and conversation. Separate observed information from inference and do not inspect unrelated private content.
- **Draft:** provide the proposed text and recipient to the user. A draft is not a sent message.
- **Send:** execute final submission only after the user has verified and confirmed the recipient and contents.

## Before sending

Check the foreground account and conversation identity. Disambiguate identical names using profile details or previous correspondence. For email, verify To, Cc, Bcc and attachments; never guess addresses. Read the composed field or inspect the screenshot after input. Do not submit unverified text. The user handles authentication, payments and verification codes.

## Outcome and uncertainty

After sending, find the corresponding new message or sent email and report the visible status. On a disconnect, timeout or ambiguous page, observe the actual result before deciding whether to continue. Repeating a send is not recovery. Experience notes record general navigation only, not private message contents or personal identity data.
