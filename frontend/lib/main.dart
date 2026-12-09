import 'package:flutter/foundation.dart';
import 'package:flutter/widgets.dart';

import 'app/app.dart';
import 'core/config/api_config.dart';
import 'core/network/api_client.dart';
import 'core/session/token_store.dart';

void main() {
  WidgetsFlutterBinding.ensureInitialized();
  runApp(
    ZyluApp(
      api: ApiClient(apiBaseUrl),
      tokenStore: !kIsWeb && defaultTargetPlatform == TargetPlatform.android
          ? AndroidTokenStore()
          : MemoryOnlyTokenStore(),
    ),
  );
}
