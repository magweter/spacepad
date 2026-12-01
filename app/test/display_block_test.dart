import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart';
import 'package:spacepad/exceptions/api_exception.dart';
import 'package:spacepad/models/display_block.dart';

void main() {
  ApiException from(int status, String body) => ApiException.fromResponse(Response(body, status));

  test('the paused code means paused, and so does the old needs-Pro code', () {
    expect(DisplayBlock.fromError(from(400, '{"message":"x","error_code":"display_paused"}')), DisplayBlock.paused);
    expect(DisplayBlock.fromError(from(400, '{"message":"x","error_code":"display_requires_pro"}')), DisplayBlock.paused);
  });

  test('servers without error codes are recognised by their message', () {
    expect(DisplayBlock.fromError(from(400, '{"message":"Display is deactivated"}')), DisplayBlock.paused);
    expect(DisplayBlock.fromError(from(400, '{"message":"This display needs Pro. Upgrade to activate it."}')), DisplayBlock.paused);
  });

  test('the room name comes along with the block', () {
    expect(from(400, '{"message":"x","error_code":"display_paused","display":{"name":"Horizon M"}}').displayName, 'Horizon M');
  });

  test('any other error is not a block', () {
    expect(DisplayBlock.fromError(from(400, '{"message":"Booking is not enabled for this display"}')), isNull);
    expect(DisplayBlock.fromError(from(404, '{"message":"Display not found","error_code":"display_paused"}')), isNull);
    expect(DisplayBlock.fromError(from(500, '<html>oops</html>')), isNull);
    expect(DisplayBlock.fromError(Exception('socket')), isNull);
  });
}
