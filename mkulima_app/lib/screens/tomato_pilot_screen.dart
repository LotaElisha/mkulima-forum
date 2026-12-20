import 'dart:convert';
import 'dart:math';
import 'dart:typed_data';

import 'package:flutter/material.dart';
import 'package:image_picker/image_picker.dart';
import 'package:provider/provider.dart';
import 'package:shared_preferences/shared_preferences.dart';

import '../providers/auth_provider.dart';
import '../providers/connectivity_provider.dart';
import '../services/api_service.dart';

const tomatoPilotBuild = bool.fromEnvironment('TOMATO_PILOT_BUILD');

class TomatoPilotScreen extends StatefulWidget {
  const TomatoPilotScreen({super.key, required this.owner});

  final String owner;

  @override
  State<TomatoPilotScreen> createState() => _TomatoPilotScreenState();
}

class _TomatoPilotScreenState extends State<TomatoPilotScreen> {
  final symptoms = TextEditingController();
  Uint8List? photo;
  Map<String, dynamic>? draft;
  Map<String, dynamic>? receipt;
  String? message;
  bool consent = false;
  bool busy = true;

  String get key => 'tomato_pilot_v1_${widget.owner}';

  @override
  void initState() {
    super.initState();
    restore();
  }

  @override
  void dispose() {
    symptoms.dispose();
    super.dispose();
  }

  Future<void> restore() async {
    try {
      final raw = (await SharedPreferences.getInstance()).getString(key);
      if (!mounted) return;
      if (raw != null) {
        final state = Map<String, dynamic>.from(jsonDecode(raw) as Map);
        draft = state['draft'] as Map<String, dynamic>?;
        receipt = state['receipt'] as Map<String, dynamic>?;
      }
    } catch (_) {
      message = 'Taarifa iliyohifadhiwa haikuweza kufunguka.';
    } finally {
      if (mounted) setState(() => busy = false);
    }
  }

  Future<void> persist(Map<String, dynamic> state) async {
    final ok = await (await SharedPreferences.getInstance()).setString(
      key, jsonEncode(state),
    );
    if (!ok) throw StateError('Failed to save pilot case locally.');
  }

  String submissionId() {
    final random = Random.secure();
    final bytes = List.generate(16, (_) => random.nextInt(256));
    bytes[6] = (bytes[6] & 15) | 64;
    bytes[8] = (bytes[8] & 63) | 128;
    final h = bytes.map((b) => b.toRadixString(16).padLeft(2, '0')).join();
    return '${h.substring(0, 8)}-${h.substring(8, 12)}-'
        '${h.substring(12, 16)}-${h.substring(16, 20)}-${h.substring(20)}';
  }

  Future<void> run(Future<void> Function() action) async {
    if (busy || context.read<AuthProvider>().user?.uuid != widget.owner) return;
    setState(() { busy = true; message = null; });
    try {
      await action();
    } catch (error) {
      if (mounted) message = ApiService.formatError(error);
    } finally {
      if (mounted) setState(() => busy = false);
    }
  }

  Future<void> pick(ImageSource source) => run(() async {
    final picture = await ImagePicker().pickImage(
      source: source, maxWidth: 1280, maxHeight: 1280, imageQuality: 75,
    );
    if (picture == null) return;
    final bytes = await picture.readAsBytes();
    final name = picture.name.toLowerCase();
    if (bytes.length > 2 * 1024 * 1024 ||
        !['.jpg', '.jpeg', '.png'].any((ext) => name.endsWith(ext))) {
      message = 'Chagua picha ya JPG au PNG isiyozidi MB 2.';
      return;
    }
    photo = bytes;
    filename = name.endsWith('.png') ? 'tomato.png' : 'tomato.jpg';
  });

  String filename = 'tomato.jpg';

  Future<void> save() => run(() async {
    final detail = symptoms.text.trim();
    if (!consent || detail.isEmpty || photo == null) {
      message = 'Weka picha, eleza tatizo na ukubali picha ikaguliwe.';
      return;
    }
    final saved = <String, dynamic>{
      'submission_id': submissionId(),
      'symptoms': detail,
      'photo': base64Encode(photo!),
      'filename': filename,
    };
    await persist({'draft': saved});
    draft = saved;
    photo = null;
    message = 'Imehifadhiwa kwenye simu. Haijatumwa bado.';
  });

  Future<void> send() {
    final api = context.read<ApiService>();
    return run(() async {
      final saved = draft!;
      final data = await api.submitTomatoPilotCase(
        submissionId: saved['submission_id'] as String,
        symptoms: saved['symptoms'] as String,
        photo: base64Decode(saved['photo'] as String),
        filename: saved['filename'] as String,
      );
      await persist({'receipt': data});
      receipt = data;
      draft = null;
    });
  }

  Future<void> refresh() {
    final api = context.read<ApiService>();
    return run(() async {
      final data = await api.getTomatoPilotCase(receipt!['id'] as String);
      await persist({'receipt': data});
      receipt = data;
    });
  }

  @override
  Widget build(BuildContext context) {
    final owner = context.watch<AuthProvider>().user?.uuid;
    final online = context.watch<ConnectivityProvider>().isOnline;
    return Scaffold(
      appBar: AppBar(
        title: const Text('Jaribio la Nyanya · Morogoro'),
        actions: [
          if (owner == widget.owner && online)
            IconButton(
              tooltip: 'Foleni ya wataalamu',
              icon: const Icon(Icons.fact_check_outlined),
              onPressed: () => Navigator.of(context).push(MaterialPageRoute(
                builder: (_) => _ReviewQueue(owner: widget.owner),
              )),
            ),
        ],
      ),
      body: owner != widget.owner
          ? const Center(child: Text('Ingia kwa akaunti iliyohifadhi ombi hili.'))
          : ListView(
              padding: const EdgeInsets.all(16),
              children: [
                if (busy) const LinearProgressIndicator(),
                if (message != null) Text(message!),
                if (receipt != null) ...[
                  Text(receipt!['status'] == 'reviewed'
                      ? 'Jibu la mtaalamu' : 'Ombi limepokelewa. Linasubiri mtaalamu.'),
                  if (receipt!['reply_sw'] case final String reply) SelectableText(reply),
                  TextButton(onPressed: !busy && online ? refresh : null,
                      child: const Text('Angalia jibu')),
                  if (receipt!['status'] == 'reviewed')
                    TextButton(onPressed: busy ? null : () => run(() async {
                      await persist({});
                      receipt = null;
                      consent = false;
                      symptoms.clear();
                    }), child: const Text('Anza ombi jipya')),
                ] else if (draft != null) ...[
                  const Text('Ombi limehifadhiwa kwenye simu. Halijatumwa bado.'),
                  FilledButton(onPressed: !busy && online ? send : null,
                      child: const Text('Tuma kwa mtaalamu')),
                  if (!online) const Text('Tuma utakapopata intaneti.'),
                  TextButton(onPressed: busy ? null : () => run(() async {
                    await persist({});
                    draft = null;
                    consent = false;
                    symptoms.clear();
                  }), child: const Text('Ondoa ombi lililohifadhiwa')),
                ] else ...[
                  const Text('Piga picha ya mmea wa nyanya na eleza dalili. '
                      'Usijumuishe sura za watu, nyaraka au taarifa za binafsi.'),
                  if (photo != null) Image.memory(photo!, height: 180, fit: BoxFit.contain),
                  Wrap(spacing: 12, children: [
                    OutlinedButton(onPressed: busy ? null : () => pick(ImageSource.camera),
                        child: const Text('Piga picha')),
                    OutlinedButton(onPressed: busy ? null : () => pick(ImageSource.gallery),
                        child: const Text('Chagua picha')),
                  ]),
                  TextField(controller: symptoms, enabled: !busy, maxLength: 1000,
                      maxLines: 3, decoration: const InputDecoration(labelText: 'Eleza ulichoona')),
                  CheckboxListTile(value: consent,
                      onChanged: busy ? null : (v) => setState(() => consent = v ?? false),
                      title: const Text('Nakubali picha na maelezo vikaguliwe na mtaalamu wa jaribio.')),
                  FilledButton(onPressed: busy ? null : save,
                      child: const Text('Hifadhi ombi')),
                ],
              ],
            ),
    );
  }
}

class _ReviewQueue extends StatefulWidget {
  const _ReviewQueue({required this.owner});

  final String owner;

  @override
  State<_ReviewQueue> createState() => _ReviewQueueState();
}

class _ReviewQueueState extends State<_ReviewQueue> {
  late Future<List<Map<String, dynamic>>> cases;
  final reply = TextEditingController();
  String? selected;
  Future<Uint8List>? photo;
  bool sending = false;
  String? error;

  @override
  void initState() {
    super.initState();
    cases = context.read<ApiService>().getTomatoPilotReviewQueue();
  }

  @override
  void dispose() {
    reply.dispose();
    super.dispose();
  }

  Future<void> approve() async {
    final id = selected;
    final text = reply.text.trim();
    if (id == null || text.isEmpty || sending ||
        context.read<AuthProvider>().user?.uuid != widget.owner) return;
    final api = context.read<ApiService>();
    setState(() { sending = true; error = null; });
    try {
      await api.reviewTomatoPilotCase(id, text);
      if (!mounted) return;
      setState(() {
        selected = null;
        photo = null;
        reply.clear();
        cases = api.getTomatoPilotReviewQueue();
      });
    } catch (e) {
      if (mounted) setState(() => error = ApiService.formatError(e));
    } finally {
      if (mounted) setState(() => sending = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final owner = context.watch<AuthProvider>().user?.uuid;
    return Scaffold(
      appBar: AppBar(title: const Text('Foleni ya wataalamu')),
      body: owner != widget.owner
          ? const Center(child: Text('Akaunti imebadilika.'))
          : FutureBuilder<List<Map<String, dynamic>>>(
              future: cases,
              builder: (context, snapshot) {
                if (snapshot.connectionState != ConnectionState.done) {
                  return const Center(child: CircularProgressIndicator());
                }
                if (snapshot.hasError) {
                  return Center(child: Text(ApiService.formatError(snapshot.error!)));
                }
                final rows = snapshot.data ?? [];
                return ListView(
                  padding: const EdgeInsets.all(16),
                  children: [
                    if (rows.isEmpty) const Text('Hakuna ombi linalosubiri.'),
                    for (final row in rows)
                      ListTile(
                        title: Text(row['symptoms'] as String),
                        subtitle: Text(row['received_at'] as String),
                        selected: selected == row['id'],
                        onTap: sending ? null : () {
                          final id = row['id'] as String;
                          setState(() {
                            selected = id;
                            reply.clear();
                            error = null;
                            photo = context.read<ApiService>().getTomatoPilotPhoto(id);
                          });
                        },
                      ),
                    if (selected != null) ...[
                      FutureBuilder<Uint8List>(
                        future: photo,
                        builder: (context, image) {
                          if (image.connectionState != ConnectionState.done) {
                            return const LinearProgressIndicator();
                          }
                          if (!image.hasData) return const Text('Picha haikupatikana.');
                          return Image.memory(image.data!, height: 220, fit: BoxFit.contain);
                        },
                      ),
                      TextField(controller: reply, enabled: !sending, maxLength: 1500,
                          maxLines: 4, decoration: const InputDecoration(labelText: 'Jibu kwa Kiswahili')),
                      if (error != null) Text(error!),
                      FilledButton(onPressed: sending ? null : approve,
                          child: const Text('Idhinisha na chapisha jibu kwa mkulima')),
                    ],
                  ],
                );
              },
            ),
    );
  }
}
